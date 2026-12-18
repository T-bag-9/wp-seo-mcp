<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Classic_HTML_Service;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Classic_HTML;

function run_v360_wave4_classic_html_tests(): void {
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

	$guard   = new Guard( new Auth() );
	$adapter = new Native_Adapter();
	$logger  = new Audit_Logger( $adapter );
	$tool    = new Tool_Classic_HTML( $guard, $logger );

	// 1. Page builder guardrails (Elementor, Gutenberg, WPBakery)
	$GLOBALS['wp_test_posts'][401] = new WP_Post( [
		'ID'           => 401,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Elementor Page',
		'post_content' => '<p>Fallback</p>',
	] );
	update_post_meta( 401, '_elementor_edit_mode', 'builder' );

	$GLOBALS['wp_test_posts'][402] = new WP_Post( [
		'ID'           => 402,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Gutenberg Post',
		'post_content' => '<!-- wp:paragraph --><p>سلام دنیا</p><!-- /wp:paragraph -->',
	] );

	$GLOBALS['wp_test_posts'][403] = new WP_Post( [
		'ID'           => 403,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'WPBakery Page',
		'post_content' => '[vc_row][vc_column]<p>سلام</p>[/vc_column][/vc_row]',
	] );

	$el_err = $tool->handle( [ 'action' => 'list_nodes', 'post_id' => 401 ] );
	$gb_err = $tool->handle( [ 'action' => 'list_nodes', 'post_id' => 402 ] );
	$vc_err = $tool->handle( [ 'action' => 'list_nodes', 'post_id' => 403 ] );

	test_assert_true( is_wp_error( $el_err ) && 'mcp_use_builder_tool' === $el_err->get_error_code(), 'W4.1: Elementor post blocked with mcp_use_builder_tool' );
	test_assert_true( is_wp_error( $gb_err ) && 'mcp_use_builder_tool' === $gb_err->get_error_code(), 'W4.2: Gutenberg post blocked with mcp_use_builder_tool' );
	test_assert_true( is_wp_error( $vc_err ) && 'mcp_use_builder_tool' === $vc_err->get_error_code(), 'W4.3: WPBakery post blocked with mcp_use_builder_tool' );

	// 2. cms_block Opt-in enforcement (blocked by default, allowed after opt-in)
	$footer_html = '<div class="wd-footer-wrap" data-block="footer-main">'
		. '<h4 id="footer-heading" class="footer-col-title text-gold" data-track="hdr">دسترسی سریع می‌خواهید؟</h4>'
		. '<p class="footer-desc">آموزشگاه زبان انگلیسی کلام — مشاوره رایگان برای ثبت‌نام دوره‌ها.</p>'
		. '<ul class="footer-links">'
		. '<li><a href="/contact-us/" class="nav-cta" data-cta="1">تماس با ما</a></li>'
		. '<li><a href="tel:+982112345678" class="phone-link">021-12345678</a></li>'
		. '</ul>'
		. '<p class="social-slot">[woodmart_social style="colored"]</p>'
		. '<script>window.__footerInit = true;</script>'
		. '</div>';

	$GLOBALS['wp_test_posts'][1098] = new WP_Post( [
		'ID'           => 1098,
		'post_type'    => 'cms_block',
		'post_status'  => 'publish',
		'post_name'    => 'footer-main',
		'post_title'   => 'فوتر اصلی سایت',
		'post_content' => $footer_html,
	] );

	$blocked_cms = $tool->handle( [ 'action' => 'list_nodes', 'post_id' => 1098 ] );
	test_assert_true( is_wp_error( $blocked_cms ) && 'mcp_post_type_forbidden' === $blocked_cms->get_error_code(), 'W4.4: cms_block is blocked by default until admin opts in' );

	// Enable opt-in for cms_block
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page', 'cms_block' ],
	] );

	// 3. list_nodes on cms_block
	$listed = $tool->handle( [ 'action' => 'list_nodes', 'post_id' => 1098 ] );
	test_assert_true( ! is_wp_error( $listed ), 'W4.5: list_nodes succeeds on cms_block after opt-in' );
	$nodes_by_path = [];
	if ( is_array( $listed ) ) {
		foreach ( $listed['nodes'] ?? [] as $n ) {
			$nodes_by_path[ $n['node_path'] ] = $n;
		}
	}

	test_assert_true( isset( $nodes_by_path['div[0]/h4[0]'] ), 'W4.6: list_nodes exposes div[0]/h4[0]' );
	test_assert_true( ! empty( $nodes_by_path['div[0]/h4[0]']['editable'] ), 'W4.7: h4 node is editable' );
	test_assert_same( 'footer-col-title text-gold', $nodes_by_path['div[0]/h4[0]']['classes'] ?? '', 'W4.8: h4 node reports CSS classes' );
	test_assert_true( isset( $nodes_by_path['div[0]/ul[0]/li[0]/a[0]'] ), 'W4.9: list_nodes exposes <a> link node' );
	test_assert_same( '/contact-us/', $nodes_by_path['div[0]/ul[0]/li[0]/a[0]']['href'] ?? '', 'W4.10: <a> node exposes href' );
	test_assert_true( isset( $nodes_by_path['div[0]/p[1]'] ) && false === ( $nodes_by_path['div[0]/p[1]']['editable'] ?? true ), 'W4.11: Shortcode paragraph is marked editable=false' );
	test_assert_same( 'contains_shortcode', $nodes_by_path['div[0]/p[1]']['lock_reason'] ?? '', 'W4.12: Shortcode lock_reason is contains_shortcode' );
	test_assert_true( ! isset( $nodes_by_path['div[0]/script[0]'] ), 'W4.13: <script> tag is excluded from listed nodes' );

	// 4. preview_update (dry_run) writes 0 changes
	$prev = $tool->handle( [
		'action'    => 'preview_update',
		'post_id'   => 1098,
		'node_path' => 'div[0]/h4[0]',
		'text'      => 'راهنمای سریع و مشاوره رایگان',
	] );
	test_assert_same( 'dry_run', $prev['status'] ?? '', 'W4.14: preview_update returns status=dry_run' );
	test_assert_same( 1, $prev['would_update_count'] ?? -1, 'W4.15: preview_update reports would_update_count=1' );
	test_assert_true( false !== strpos( $GLOBALS['wp_test_posts'][1098]->post_content, 'دسترسی سریع می‌خواهید؟' ), 'W4.16: preview_update does not modify post_content' );

	// 5. Security & validation checks
	$sc_lock_err = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1098,
		'node_path' => 'div[0]/p[1]',
		'text'      => 'تلاش برای تخریب شورت‌کد',
	] );
	test_assert_true( is_wp_error( $sc_lock_err ) && 'mcp_classic_html_validation_failed' === $sc_lock_err->get_error_code(), 'W4.17: Editing shortcode node is blocked' );

	$sc_inject_err = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1098,
		'node_path' => 'div[0]/h4[0]',
		'text'      => 'متن [evil_shortcode]',
	] );
	test_assert_true( is_wp_error( $sc_inject_err ) && 'mcp_classic_html_validation_failed' === $sc_inject_err->get_error_code(), 'W4.18: Injecting shortcode into node text is blocked' );

	$xss_href_err = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1098,
		'node_path' => 'div[0]/ul[0]/li[0]/a[0]',
		'href'      => 'javascript:alert(1)',
	] );
	test_assert_true( is_wp_error( $xss_href_err ) && 'mcp_classic_html_validation_failed' === $xss_href_err->get_error_code(), 'W4.19: javascript: href is blocked' );

	$hash_err = $tool->handle( [
		'action'        => 'update_node',
		'post_id'       => 1098,
		'node_path'     => 'div[0]/h4[0]',
		'text'          => 'تست هش اشتباه',
		'expected_hash' => '0000000000000000000000000000000000000000000000000000000000000000',
	] );
	test_assert_true( is_wp_error( $hash_err ) && 'mcp_classic_html_validation_failed' === $hash_err->get_error_code(), 'W4.20: expected_hash mismatch blocks stale edit' );

	// 6. Live update_node with expected_hash + Read-After-Write verification + Attribute & ZWNJ preservation
	$h4_hash  = (string) ( $nodes_by_path['div[0]/h4[0]']['node_hash'] ?? '' );
	$upd_node = $tool->handle( [
		'action'        => 'update_node',
		'post_id'       => 1098,
		'node_path'     => 'div[0]/h4[0]',
		'text'          => 'دسترسی سریع و مشاوره رایگان کلام',
		'expected_hash' => $h4_hash,
	] );
	test_assert_true( ! is_wp_error( $upd_node ), 'W4.21: update_node succeeds with matching expected_hash' );
	test_assert_same( 'applied', $upd_node['status'] ?? '', 'W4.22: update_node status is applied' );
	test_assert_same( true, $upd_node['verification']['verified'] ?? false, 'W4.23: Classic_HTML_Mutation_Handler verifies written state' );
	test_assert_same( 'verified', $upd_node['verification']['status'] ?? '', 'W4.24: Verification status is exact "verified"' );

	$html_after = $GLOBALS['wp_test_posts'][1098]->post_content;
	test_assert_true( false !== strpos( $html_after, 'id="footer-heading"' ) && false !== strpos( $html_after, 'class="footer-col-title text-gold"' ) && false !== strpos( $html_after, 'data-track="hdr"' ), 'W4.25: All HTML attributes (id, class, data-*) preserved intact' );
	test_assert_true( false !== strpos( $html_after, 'ثبت‌نام' ), 'W4.26: Persian ZWNJ (نیم‌فاصله) preserved intact' );
	test_assert_true( false !== strpos( $html_after, '[woodmart_social style="colored"]' ), 'W4.27: Sibling shortcode untouched' );
	test_assert_true( false !== strpos( $html_after, 'window.__footerInit = true;' ), 'W4.28: Sibling <script> untouched' );

	// 7. batch_update_nodes (atomic live update + idempotency + rollback conflict + forced rollback)
	$batch_res = $tool->handle( [
		'action'          => 'batch_update_nodes',
		'post_id'         => 1098,
		'idempotency_key' => 'footer_batch_v360_01',
		'items'           => [
			[
				'node_path'   => 'div[0]/ul[0]/li[0]/a[0]',
				'text'        => 'ارتباط و مشاوره رایگان',
				'href'        => '/contact/',
				'is_external' => true,
				'nofollow'    => true,
			],
			[
				'node_path' => 'div[0]/ul[0]/li[1]/a[0]',
				'text'      => '021-88889999',
				'href'      => 'tel:+982188889999',
			],
		],
	] );
	test_assert_true( ! is_wp_error( $batch_res ), 'W4.29: batch_update_nodes succeeds atomically' );
	test_assert_same( 'applied', $batch_res['status'] ?? '', 'W4.30: batch_update_nodes status is applied' );
	test_assert_same( 2, $batch_res['updated_count'] ?? -1, 'W4.31: updated_count is 2' );
	test_assert_same( 'verified', $batch_res['verification']['status'] ?? '', 'W4.32: batch verification status is verified' );
	test_assert_same( 2, $batch_res['verification']['verified_count'] ?? -1, 'W4.33: batch verified_count is 2' );

	$link0 = Classic_HTML_Service::read_node_state( 1098, 'div[0]/ul[0]/li[0]/a[0]' );
	$link1 = Classic_HTML_Service::read_node_state( 1098, 'div[0]/ul[0]/li[1]/a[0]' );
	test_assert_same( '/contact/', $link0['href'] ?? '', 'W4.34: Link 0 href updated' );
	test_assert_same( true, $link0['is_external'] ?? false, 'W4.35: Link 0 target=_blank set' );
	test_assert_same( true, $link0['nofollow'] ?? false, 'W4.36: Link 0 rel=nofollow set' );
	test_assert_same( 'tel:+982188889999', $link1['href'] ?? '', 'W4.37: Link 1 tel: URI updated' );

	// Idempotency replay
	$replay = $tool->handle( [
		'action'          => 'batch_update_nodes',
		'post_id'         => 1098,
		'idempotency_key' => 'footer_batch_v360_01',
		'items'           => [
			[ 'node_path' => 'div[0]/h4[0]', 'text' => 'نباید اجرا شود' ],
		],
	] );
	test_assert_same( 'duplicate_ignored', $replay['status'] ?? '', 'W4.38: Duplicate idempotency_key ignored' );

	// Rollback conflict & forced rollback
	$batch_log_id = (int) ( $batch_res['log_id'] ?? 0 );
	Classic_HTML_Service::apply_updates( 1098, [ [ 'node_path' => 'div[0]/ul[0]/li[1]/a[0]', 'text' => '021-99990000' ] ] );
	$rb_conflict = $logger->rollback( $batch_log_id, false );
	test_assert_true( is_wp_error( $rb_conflict ) && 'mcp_rollback_conflict' === $rb_conflict->get_error_code(), 'W4.39: Rollback detects manual edit and returns mcp_rollback_conflict' );

	$rb_ok = $logger->rollback( $batch_log_id, true );
	test_assert_true( true === $rb_ok, 'W4.40: Forced rollback succeeds atomically' );
	$link0_rev = Classic_HTML_Service::read_node_state( 1098, 'div[0]/ul[0]/li[0]/a[0]' );
	$link1_rev = Classic_HTML_Service::read_node_state( 1098, 'div[0]/ul[0]/li[1]/a[0]' );
	test_assert_same( '/contact-us/', $link0_rev['href'] ?? '', 'W4.41: Link 0 href reverted' );
	test_assert_same( false, $link0_rev['is_external'] ?? true, 'W4.42: Link 0 is_external reverted' );
	test_assert_same( 'tel:+982112345678', $link1_rev['href'] ?? '', 'W4.43: Link 1 tel: URI reverted' );

	// 8. Staging mode + stale snapshot check
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'allowed_post_types' => [ 'post', 'page', 'cms_block' ],
	] );
	$staged = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1098,
		'node_path' => 'div[0]/h4[0]',
		'text'      => 'تیتر استیج‌شده فوتر',
	] );
	test_assert_same( 'staged_for_approval', $staged['status'] ?? '', 'W4.44: Staging mode returns staged_for_approval' );
	$staged_log_id = (int) ( $staged['log_id'] ?? 0 );
	$apply_ok      = $logger->apply_staged( $staged_log_id );
	test_assert_true( true === $apply_ok, 'W4.45: apply_staged applies classic_html:node cleanly' );
	test_assert_same( 'تیتر استیج‌شده فوتر', Classic_HTML_Service::read_node_state( 1098, 'div[0]/h4[0]' )['html'] ?? '', 'W4.46: Staged Classic HTML text applied' );

	// 9. Runtime boot & profile registration check
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'staging',
		'tool_profile'       => 'content_editor',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$rt_editor = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $rt_editor['registry']->has( 'edit_classic_html_text' ), 'W4.47: content_editor profile registers edit_classic_html_text' );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'read_only',
		'tool_profile'       => 'audit_only',
		'allowed_post_types' => [ 'post', 'page' ],
	] );
	$rt_audit = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( ! $rt_audit['registry']->has( 'edit_classic_html_text' ), 'W4.48: audit_only profile hides edit_classic_html_text' );

	// 10. Roundtrip (&, <br />), inline-only KSES, lossless inline rollback, rel restore, shortcode & preservation, /\evil.com, and OAuth headers
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page', 'cms_block' ],
	] );

	$edge_html = '<div class="wrap">'
		. '<h2>آموزش <strong>تخصصی</strong> زبان</h2>'
		. '<p class="intro">متن اولیه پاراگراف</p>'
		. '<p class="sc-slot">[custom_sc url="https://a.com/?x=1&y=2"]</p>'
		. '<a href="/docs" rel="nofollow sponsored" class="doc-link">مستندات</a>'
		. '</div>';

	$GLOBALS['wp_test_posts'][1099] = new WP_Post( [
		'ID'           => 1099,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'classic-edge-cases',
		'post_title'   => 'تست لبه‌های Classic HTML',
		'post_content' => $edge_html,
	] );

	// 10.1 '&' in heading: verify_written_state & rollback both succeed without mismatch
	$amp_upd = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1099,
		'node_path' => 'div[0]/h2[0]',
		'text'      => 'SEO & AI Strategy',
	] );
	test_assert_true( ! is_wp_error( $amp_upd ) && 'verified' === ( $amp_upd['verification']['status'] ?? '' ), 'W4.49: Heading with "&" passes Read-After-Write verification' );
	$amp_rb = $logger->rollback( (int) ( $amp_upd['log_id'] ?? 0 ), false );
	test_assert_true( true === $amp_rb, 'W4.50: Rollback of heading with "&" succeeds without conflict' );
	test_assert_same( 'آموزش <strong>تخصصی</strong> زبان', Classic_HTML_Service::read_node_state( 1099, 'div[0]/h2[0]' )['html'] ?? '', 'W4.51: Lossless rollback preserves <strong> inside <h2>' );

	// 10.2 Sibling shortcode '&' is preserved byte-for-byte
	test_assert_true( false !== strpos( $GLOBALS['wp_test_posts'][1099]->post_content, '[custom_sc url="https://a.com/?x=1&y=2"]' ), 'W4.52: Sibling shortcode with "&" is preserved intact' );

	// 10.3 Inline-only KSES strips <code> and <div> inside <p> so node stays editable & rollbackable
	$code_upd = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1099,
		'node_path' => 'div[0]/p[0]',
		'text'      => 'متن <br /> با <code>wp-cli</code> و <div>بلوک</div> و <strong>بولد</strong>',
	] );
	test_assert_true( ! is_wp_error( $code_upd ) && 'verified' === ( $code_upd['verification']['status'] ?? '' ), 'W4.53: <p> with <br /> and stripped <code>/<div> verifies cleanly' );
	$p_after = Classic_HTML_Service::read_node_state( 1099, 'div[0]/p[0]' );
	test_assert_true( ! empty( $p_after['editable'] ), 'W4.54: <p> remains editable=true after inline-only KSES' );
	test_assert_true( false === strpos( (string) ( $p_after['html'] ?? '' ), '<code>' ) && false === strpos( (string) ( $p_after['html'] ?? '' ), '<div>' ), 'W4.55: <code> and <div> stripped from <p> update' );
	test_assert_true( true === $logger->rollback( (int) ( $code_upd['log_id'] ?? 0 ), false ), 'W4.56: <p> update rolls back cleanly' );

	// 10.4 is_external=true rollback restores exact original rel attribute
	$ext_upd = $tool->handle( [
		'action'      => 'update_node',
		'post_id'     => 1099,
		'node_path'   => 'div[0]/a[0]',
		'is_external' => true,
	] );
	test_assert_true( ! is_wp_error( $ext_upd ) && 'verified' === ( $ext_upd['verification']['status'] ?? '' ), 'W4.57: is_external=true update verified' );
	test_assert_true( true === $logger->rollback( (int) ( $ext_upd['log_id'] ?? 0 ), false ), 'W4.58: is_external rollback succeeds' );
	$a_rev = Classic_HTML_Service::read_node_state( 1099, 'div[0]/a[0]' );
	test_assert_same( 'nofollow sponsored', $a_rev['rel'] ?? '', 'W4.59: Original rel attribute restored without leftover noopener/noreferrer' );

	// 10.5 Backslash open-redirect /\evil.com blocked
	$bs_err = $tool->handle( [
		'action'    => 'update_node',
		'post_id'   => 1099,
		'node_path' => 'div[0]/a[0]',
		'href'      => '/\\evil.com',
	] );
	test_assert_true( is_wp_error( $bs_err ) && 'mcp_classic_html_validation_failed' === $bs_err->get_error_code(), 'W4.60: Backslash open-redirect href blocked' );

	// 10.6 classic_html:batch multi-row diff rendering
	$ch_diff = \WP_SEO_MCP\Admin\Admin_Preview_Renderer::render_classic_html_batch_diff(
		wp_json_encode( [ 'items' => [ [ 'node_path' => 'div[0]/p[0]', 'tag' => 'p', 'text' => 'قدیم' ] ] ] ),
		wp_json_encode( [ 'items' => [ [ 'node_path' => 'div[0]/p[0]', 'tag' => 'p', 'text' => 'جدید <script>x</script>' ] ] ] )
	);
	test_assert_true( false !== strpos( $ch_diff, 'Classic HTML Batch' ) && false === strpos( $ch_diff, '<script>' ), 'W4.61: Admin_Preview_Renderer renders escaped Classic HTML Batch table' );

	// 10.7 Guard::require_scope('technical_admin') enforces manage_options even when token-authenticated
	$GLOBALS['wp_test_users'][2] = (object) [
		'ID'   => 2,
		'caps' => [ 'edit_post' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 2 );
	$tech_auth = new Auth();
	$tech_auth->set_client_context( 'tok_test', [ 'read_only', 'technical_admin' ] );
	$tech_guard = new Guard( $tech_auth );
	$tech_err   = $tech_guard->require_scope( 'technical_admin' );
	test_assert_true( is_wp_error( $tech_err ) && 'mcp_capability_denied' === $tech_err->get_error_code(), 'W4.62: Token with technical_admin is denied when bound user lacks manage_options' );
	wp_set_current_user( 1 );

	// 10.8 OAuth_Server::handle_authorize() sets anti-clickjacking headers
	update_option( \WP_SEO_MCP\Security\OAuth_Server::CLIENTS_OPTION_KEY, [
		'wsmcp_cli_test' => [
			'client_id'     => 'wsmcp_cli_test',
			'client_name'   => 'Test Client',
			'redirect_uris' => [ 'https://client.example.com/cb' ],
		],
	] );
	$oauth_srv = new \WP_SEO_MCP\Security\OAuth_Server();
	$auth_req  = new WP_REST_Request(
		[],
		'',
		'GET',
		'/seo-mcp/v1/oauth/authorize',
		[
			'client_id'             => 'wsmcp_cli_test',
			'redirect_uri'          => 'https://client.example.com/cb',
			'response_type'         => 'code',
			'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
			'code_challenge_method' => 'S256',
			'state'                 => 'st1',
		]
	);
	$auth_resp = $oauth_srv->handle_authorize( $auth_req );
	$auth_hdrs = $auth_resp->get_headers();
	test_assert_same( 'DENY', $auth_hdrs['X-Frame-Options'] ?? '', 'W4.63: OAuth consent response sets X-Frame-Options: DENY' );
	test_assert_same( "frame-ancestors 'none'", $auth_hdrs['Content-Security-Policy'] ?? '', 'W4.64: OAuth consent response sets CSP frame-ancestors none' );
}
