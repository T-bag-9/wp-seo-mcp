<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\AIOSEO_Adapter;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEOPress_Adapter;
use WP_SEO_MCP\Admin\Settings_Page;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Gutenberg_Blocks;
use WP_SEO_MCP\Tools\Tool_Internal_Links_Manager;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_p1_fixes_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'           => 1,
		'user_login'   => 'admin',
		'display_name' => 'Admin',
		'caps'         => [
			'edit_post'         => true,
			'edit_posts'        => true,
			'edit_others_posts' => true,
			'manage_options'    => true,
			'manage_categories' => true,
			'unfiltered_html'   => true,
		],
	];
	wp_set_current_user( 1 );

	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_p1', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );

	$GLOBALS['wp_test_posts'][1100] = new WP_Post(
		[
			'ID'           => 1100,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'p1-target',
			'post_title'   => 'P1 Target Post',
			'post_content' => '<p>Body</p>',
		]
	);

	// =========================================================================
	// P1.1a: Bulk_Job_Runner stale stepping lock recovery (>120s)
	// =========================================================================
	$runner = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth );
	$job    = $runner->create_job( Bulk_Job_Runner::JOB_BULK_META, [ [ 'post_id' => 1100, 'title' => 'Recovered Bulk Title' ] ] );
	$bid    = (string) ( $job['batch_id'] ?? '' );

	// Fresh stepping lock (10s old) must still be rejected.
	foreach ( $GLOBALS['wpdb']->tables[ $runner->get_table_name() ] as &$jrow ) {
		if ( ( $jrow['batch_id'] ?? '' ) === $bid ) {
			$jrow['status']     = Bulk_Job_Runner::STATUS_STEPPING;
			$jrow['updated_at'] = gmdate( 'Y-m-d H:i:s', time() - 10 );
		}
	}
	unset( $jrow );
	test_assert_error_code( 'mcp_concurrent_job_step', $runner->run_step( $bid, 1 ), 'P1.1a: fresh stepping lock (<120s) is rejected' );

	// Stale stepping lock (180s old) must auto-recover and complete.
	foreach ( $GLOBALS['wpdb']->tables[ $runner->get_table_name() ] as &$jrow ) {
		if ( ( $jrow['batch_id'] ?? '' ) === $bid ) {
			$jrow['status']     = Bulk_Job_Runner::STATUS_STEPPING;
			$jrow['updated_at'] = gmdate( 'Y-m-d H:i:s', time() - 180 );
		}
	}
	unset( $jrow );
	$rec_step = $runner->run_step( $bid, 1 );
	test_assert_same( 'completed', $rec_step['status'] ?? '', 'P1.1a: stale stepping lock (>120s) auto-recovers and completes' );
	test_assert_same( 'Recovered Bulk Title', $adapter->get_field( 1100, 'title' ), 'P1.1a: recovered bulk job saved SEO title' );

	// =========================================================================
	// P1.1b: Audit_Logger stale applying / reverting lock recovery (>120s)
	// =========================================================================
	$adapter->update_field( 1100, 'title', 'Before Stale Lock' );
	$stale_apply_id = $logger->record( 'update_seo_metadata', 1100, 'seo:title', 'Before Stale Lock', 'After Stale Apply', Audit_Logger::STATUS_PENDING );
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['status'] = Audit_Logger::STATUS_APPLYING;

	// Fresh locked_at timestamp -> rejected.
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['locked_at'] = gmdate( 'Y-m-d H:i:s', time() - 15 );
	test_assert_error_code( 'mcp_concurrent_mutation', $logger->apply_staged( $stale_apply_id ), 'P1.1b: fresh applying lock (<120s) rejected' );

	// Stale locked_at timestamp (>120s) -> auto-recovered and applied.
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['locked_at'] = gmdate( 'Y-m-d H:i:s', time() - 180 );
	test_assert_true( true === $logger->apply_staged( $stale_apply_id ), 'P1.1b: stale applying lock (>120s) auto-recovers and applies' );
	test_assert_same( 'After Stale Apply', $adapter->get_field( 1100, 'title' ), 'P1.1b: stale-recovered apply_staged wrote new title' );
	test_assert_true( null === ( $GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['locked_at'] ?? null ), 'P1.1b: locked_at cleared to NULL after apply' );

	// Stale reverting lock (>120s) -> auto-recovered and rolled back.
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['status']    = Audit_Logger::STATUS_REVERTING;
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['locked_at'] = gmdate( 'Y-m-d H:i:s', time() - 180 );
	test_assert_true( true === $logger->rollback( $stale_apply_id, false ), 'P1.1b: stale reverting lock (>120s) auto-recovers and rolls back' );
	test_assert_same( 'Before Stale Lock', $adapter->get_field( 1100, 'title' ), 'P1.1b: stale-recovered rollback restored old title' );
	test_assert_true( null === ( $GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $stale_apply_id ]['locked_at'] ?? null ), 'P1.1b: locked_at cleared to NULL after rollback' );

	// =========================================================================
	// P1.2a: Controls_Mutation_Handler control:robots empty-array conflict, order-insensitivity, SEOPress/AIOSEO parity
	// =========================================================================
	$adapter->update_robots( 1100, [] );
	$id_empty_robots = $logger->record( 'manage_seo_controls', 1100, 'control:robots', '["noindex"]', '[]', Audit_Logger::STATUS_APPLIED );
	$adapter->update_robots( 1100, [ 'noindex' ] ); // Manual edit after MCP cleared robots!
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_empty_robots, false ), 'P1.2a: detects manual noindex added when logged new_value was []' );

	$adapter->update_robots( 1100, [ 'nofollow', 'noindex' ] );
	$id_order_robots = $logger->record( 'manage_seo_controls', 1100, 'control:robots', '[]', '["noindex","nofollow"]', Audit_Logger::STATUS_APPLIED );
	test_assert_true( true === $logger->rollback( $id_order_robots, false ), 'P1.2a: reordered robots directives do NOT trigger false rollback conflict' );

	$sp_adapter = new SEOPress_Adapter();
	$sp_logger  = new Audit_Logger( $sp_adapter, $auth );
	$sp_adapter->update_robots( 1100, [ 'noindex', 'follow' ] );
	$id_sp_rob = $sp_logger->record( 'manage_seo_controls', 1100, 'control:robots', '[]', '["noindex","follow"]', Audit_Logger::STATUS_APPLIED );
	test_assert_true( true === $sp_logger->rollback( $id_sp_rob, false ), 'P1.2a: SEOPress implicit follow does NOT cause false rollback conflict' );

	$aio_adapter = new AIOSEO_Adapter();
	$aio_logger  = new Audit_Logger( $aio_adapter, $auth );
	$aio_adapter->update_robots( 1100, [ 'index', 'follow' ] );
	$id_aio_rob = $aio_logger->record( 'manage_seo_controls', 1100, 'control:robots', '["noindex"]', '["index","follow"]', Audit_Logger::STATUS_APPLIED );
	test_assert_true( true === $aio_logger->rollback( $id_aio_rob, false ), 'P1.2a: AIOSEO implicit index/follow does NOT cause false rollback conflict' );

	// =========================================================================
	// P1.2b: Schema_Site_Mutation_Handler site:llms_txt rollback when live == old
	// =========================================================================
	update_option( Llms_Runtime::OPTION_KEY, '# Original LLMS', false );
	$id_llms = $logger->record( 'audit_site_health', 0, 'site:llms_txt', '# Original LLMS', '# Updated LLMS', Audit_Logger::STATUS_APPLIED );
	test_assert_true( true === $logger->rollback( $id_llms, true ), 'P1.2b: site:llms_txt rollback succeeds when live option already equals old_value' );

	// =========================================================================
	// P1.2c: Elementor rollback saves revision + DOM Helper refuses $$type overwrite
	// =========================================================================
	$el_classic = '[{"id":"w_el","elType":"widget","widgetType":"heading","settings":{"title":"New Classic","header_size":"h2"}}]';
	update_post_meta( 1100, '_elementor_data', $el_classic );
	$id_el_rb = $logger->record(
		'edit_elementor_text',
		1100,
		'elementor:widget',
		(string) wp_json_encode( [ 'widget_id' => 'w_el', 'widget_type' => 'heading', 'field' => 'title', 'text' => 'Old Classic' ] ),
		(string) wp_json_encode( [ 'widget_id' => 'w_el', 'widget_type' => 'heading', 'field' => 'title', 'text' => 'New Classic' ] ),
		Audit_Logger::STATUS_APPLIED
	);
	$GLOBALS['wp_test_revisions'] = [];
	test_assert_true( true === $logger->rollback( $id_el_rb, false ), 'P1.2c: Elementor rollback succeeds' );
	test_assert_true( in_array( 1100, $GLOBALS['wp_test_revisions'], true ), 'P1.2c: Elementor rollback triggers wp_save_post_revision()' );

	$el_atomic_json = '[{"id":"w_at","elType":"widget","widgetType":"heading","settings":{"title":{"$$type":"string","value":"Atomic Protected"}}}]';
	update_post_meta( 1100, '_elementor_data', $el_atomic_json );
	test_assert_same( false, Elementor_DOM_Helper::update_widget_text( 1100, [ 'widget_id' => 'w_at', 'field' => 'title', 'text' => 'Overwrite Attempt' ] ), 'P1.2c: Elementor_DOM_Helper refuses to overwrite $$type atomic prop' );

	// =========================================================================
	// P1.2d: Tool_Gutenberg_Blocks KSES-aligned logging -> clean rollback
	// =========================================================================
	$GLOBALS['wp_test_posts'][1101] = new WP_Post(
		[
			'ID'           => 1101,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'p1-gb-kses',
			'post_title'   => 'Gutenberg KSES Test',
			'post_content' => '<!-- wp:paragraph --><p>Original paragraph.</p><!-- /wp:paragraph -->',
		]
	);
	$gb_tool = new Tool_Gutenberg_Blocks( $guard, $logger );
	$gb_upd  = $gb_tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 1101,
			'block_path' => '0',
			'text'       => '<strong>مهم</strong><script>alert(1)</script>',
		]
	);
	test_assert_same( 'applied', $gb_upd['status'] ?? '', 'P1.2d: Gutenberg update applied' );
	test_assert_true( true === $logger->rollback( (int) $gb_upd['log_id'], false ), 'P1.2d: Gutenberg rollback succeeds without false KSES conflict' );

	// =========================================================================
	// P1.2e: Internal_Link_Engine skips [shortcodes] & preserves <iframe> with unfiltered_html
	// =========================================================================
	$sc_html = '<p>[aparat_video title="آموزش سئو وردپرس"] راهنمای کامل آموزش سئو وردپرس اینجا است.</p>';
	$sc_res  = Internal_Link_Engine::insert_link_into_html( $sc_html, 'آموزش سئو وردپرس', 'https://example.com/seo-guide/' );
	test_assert_true( is_array( $sc_res ), 'P1.2e: insert_link_into_html matches outside shortcode' );
	test_assert_true( false !== strpos( $sc_res['html'] ?? '', '[aparat_video title="آموزش سئو وردپرس"]' ), 'P1.2e: shortcode attribute remains completely untouched' );
	test_assert_true( false !== strpos( $sc_res['html'] ?? '', 'راهنمای کامل <a href="https://example.com/seo-guide/">آموزش سئو وردپرس</a>' ), 'P1.2e: link inserted only in safe text outside shortcode' );

	$GLOBALS['wp_test_posts'][1102] = new WP_Post(
		[
			'ID'           => 1102,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'p1-iframe-post',
			'post_title'   => 'Iframe Post',
			'post_content' => '<iframe src="https://www.aparat.com/video/embed/123"></iframe><p>آموزش کامل سئو وردپرس برای مدیران سایت.</p>',
		]
	);
	$indexer   = new Content_Indexer( $guard, $adapter );
	$il_engine = new Internal_Link_Engine( $indexer );
	$il_tool   = new Tool_Internal_Links_Manager( $guard, $il_engine, $logger, $indexer );
	$il_apply  = $il_tool->handle(
		[
			'action'         => 'apply_insert',
			'source_post_id' => 1102,
			'target_url'     => '/p1-target/',
			'anchor_text'    => 'سئو وردپرس',
		]
	);
	test_assert_same( 'applied', $il_apply['status'] ?? '', 'P1.2e: link insert applied on classic post with iframe' );
	test_assert_true( false !== strpos( $GLOBALS['wp_test_posts'][1102]->post_content, '<iframe src="https://www.aparat.com/video/embed/123"></iframe>' ), 'P1.2e: <iframe> embed preserved for unfiltered_html user' );
	test_assert_true( true === $logger->rollback( (int) $il_apply['log_id'], false ), 'P1.2e: link insert with iframe rolls back cleanly without conflict' );

	// =========================================================================
	// P1.3: Settings_Page lazy runtime does NOT boot runtime during register()
	// =========================================================================
	$boot_calls = 0;
	$lazy_page  = new Settings_Page(
		null,
		null,
		null,
		static function () use ( &$boot_calls, $logger, $adapter ): array {
			$boot_calls++;
			return [
				'logger'  => $logger,
				'adapter' => $adapter,
			];
		}
	);
	$lazy_page->register();
	test_assert_same( 0, $boot_calls, 'P1.3: Settings_Page::register() does NOT invoke runtime_loader eagerly' );

	$prev_get = $_GET;
	$_GET     = [ 'tab' => 'logs' ];
	ob_start();
	$lazy_page->render_page();
	$logs_html = (string) ob_get_clean();
	$_GET      = $prev_get;
	test_assert_same( 1, $boot_calls, 'P1.3: Settings_Page::render_page() invokes runtime_loader lazily exactly once' );
	test_assert_true( false !== strpos( $logs_html, 'تاریخچه' ), 'P1.3: lazy Settings_Page renders logs tab cleanly' );

	// =========================================================================
	// P1.4: Main_Content_Extractor no <head><title> leak + Tool_Rendered_Content single-pass
	// =========================================================================
	$full_doc = '<!DOCTYPE html><html lang="fa"><head><title>عنوان پنجره مرورگر نباید شمارش شود</title></head><body><p>سلام دنیای سئو</p></body></html>';
	$ext_full = Main_Content_Extractor::extract( $full_doc, 'full' );
	test_assert_same( 3, $ext_full['word_count'] ?? -1, 'P1.4: Main_Content_Extractor excludes <head><title> from word_count on full HTML document' );

	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<!DOCTYPE html><html><head><title>Page Title</title><meta name="description" content="Meta Desc"><link rel="canonical" href="https://example.com/p1-target/"></head><body><header><a href="/nav1">منو</a></header><main><h1>تیتر اصلی</h1><p>متن بدنه اصلی صفحه با <a href="https://example.com/p1-iframe-post/" rel="nofollow">لینک بدنه</a></p></main></body></html>',
		],
	];
	$rnd_tool = new Tool_Rendered_Content( $guard, $adapter );
	$rnd_res  = $rnd_tool->handle( [ 'action' => 'audit_page', 'post_id' => 1100, 'force_refresh' => true, 'scope' => 'main' ] );
	test_assert_same( 'Page Title', $rnd_res['title'] ?? '', 'P1.4: Tool_Rendered_Content extracts <title> in main scope' );
	test_assert_same( 1, $rnd_res['links']['internal_count'] ?? -1, 'P1.4: Tool_Rendered_Content strips header links in main scope' );
	test_assert_same( 'nofollow', $rnd_res['links']['internal_links'][0]['rel'] ?? '', 'P1.4: Tool_Rendered_Content preserves rel attribute in main scope' );

	// =========================================================================
	// P1.5: Tool_Site_Health Elementor text-editor broken links + sitemap_truncated guard
	// =========================================================================
	$GLOBALS['wp_test_posts'][1103] = new WP_Post(
		[
			'ID'           => 1103,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'p1-el-broken',
			'post_title'   => 'EL Broken Links',
			'post_content' => '',
		]
	);
	update_post_meta(
		1103,
		'_elementor_data',
		wp_json_encode(
			[
				[
					'id'         => 'w_txt',
					'elType'     => 'widget',
					'widgetType' => 'text-editor',
					'settings'   => [ 'editor' => '<p>See <a href="https://example.org/dead-in-editor">dead link</a></p>' ],
				],
			]
		)
	);
	$health_tool = new Tool_Site_Health( $guard, $adapter, $logger );
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 404 ], 'body' => '' ],
	];
	$bl_el = $health_tool->handle( [ 'action' => 'check_broken_links', 'post_id' => 1103 ] );
	test_assert_same( 1, $bl_el['summary']['broken_count'] ?? -1, 'P1.5: check_broken_links detects broken <a href> inside Elementor text-editor widget' );

	// Sitemap with 505 URLs -> sitemap_truncated=true -> must NOT emit false indexable_post_missing_from_sitemap!
	$locs_xml = '';
	for ( $i = 1; $i <= 505; $i++ ) {
		$locs_xml .= '<url><loc>https://example.com/item-' . $i . '/</loc></url>';
	}
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $locs_xml . '</urlset>',
		],
	];
	$sm_res    = $health_tool->handle( [ 'action' => 'audit_sitemap' ] );
	$sm_issues = array_column( $sm_res['findings'] ?? [], 'issue' );
	test_assert_same( true, $sm_res['summary']['sitemap_truncated'] ?? false, 'P1.5: audit_sitemap marks sitemap_truncated=true when >=500 URLs' );
	test_assert_true( ! in_array( 'indexable_post_missing_from_sitemap', $sm_issues, true ), 'P1.5: truncated sitemap does NOT emit false indexable_post_missing_from_sitemap' );
}
