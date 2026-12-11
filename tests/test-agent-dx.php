<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Main_Content_Extractor;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Diagnose_Page;
use WP_SEO_MCP\Tools\Tool_Schema_Graph;

function run_agent_dx_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [
			'edit_post'         => true,
			'edit_posts'        => true,
			'edit_others_posts' => true,
			'manage_options'    => true,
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

	// =========================================================================
	// 1. Main_Content_Extractor: strips <header><nav> (20 mega-menu links) & <footer>
	// =========================================================================
	$nav_links = '';
	for ( $i = 1; $i <= 20; $i++ ) {
		$nav_links .= '<a href="https://example.com/menu-' . $i . '">منو ' . $i . '</a>';
	}
	$sample_html = '<html><body>'
		. '<header><nav>' . $nav_links . '</nav></header>'
		. '<main><h1>راهنمای جامع بهینه‌سازی سئو</h1><p>این یک متن فارسی برای بررسی استخراج دقیق بدنه اصلی صفحه است و فقط یک <a href="https://example.com/target-guide">لینک داخلی بدنه</a> دارد.</p></main>'
		. '<footer><a href="https://example.com/privacy">حریم خصوصی</a></footer>'
		. '</body></html>';

	$extracted_main = Main_Content_Extractor::extract( $sample_html, 'main' );
	test_assert_same( 'main', $extracted_main['container_matched'] ?? '', 'Main_Content_Extractor matches <main> container' );
	test_assert_same( 1, $extracted_main['links']['internal_count'] ?? -1, 'Main_Content_Extractor main scope strips 20 header + 1 footer links, keeping only 1 body link' );
	test_assert_same( '/target-guide', $extracted_main['links']['internal_samples'][0]['path'] ?? '', 'Main_Content_Extractor preserves body link path' );
	test_assert_same( 'راهنمای جامع بهینه‌سازی سئو', $extracted_main['headings']['h1'][0] ?? '', 'Main_Content_Extractor preserves Persian H1 cleanly' );

	$extracted_full = Main_Content_Extractor::extract( $sample_html, 'full', 50 );
	test_assert_same( 22, $extracted_full['links']['internal_count'] ?? -1, 'Main_Content_Extractor full scope includes all 22 internal links' );

	// =========================================================================
	// 2. Tool_Diagnose_Page: compact/full, include filter, private/protected block, readOnlyHint
	// =========================================================================
	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_dx_test', [ 'read_only', 'meta_write' ] );
	$guard   = new Guard( $auth );
	$indexer = new Content_Indexer( $guard, $adapter );
	$store   = new GSC_Store();

	$GLOBALS['wp_test_posts'][950] = new WP_Post(
		[
			'ID'           => 950,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'diagnose-target',
			'post_title'   => 'Diagnose Target Post',
			'post_content' => '<main><p>' . str_repeat( 'سئو ', 50 ) . '<a href="https://example.com/other-post">ادامه</a></p></main>',
		]
	);
	$adapter->update_field( 950, 'title', 'SEO Title' );
	$adapter->update_field( 950, 'description', 'SEO Description for diagnose page.' );
	Schema_Runtime::save_overrides(
		950,
		[
			'entities' => [
				'faq_1' => [ '@type' => 'FAQPage', 'mainEntity' => [] ],
			],
		]
	);

	$GLOBALS['wp_test_posts'][951] = new WP_Post(
		[
			'ID'          => 951,
			'post_type'   => 'post',
			'post_status' => 'private',
			'post_title'  => 'Private Post',
		]
	);
	$GLOBALS['wp_test_posts'][952] = new WP_Post(
		[
			'ID'            => 952,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_password' => 'secret123',
			'post_title'    => 'Protected Post',
		]
	);

	$dx_registry = new Tool_Registry();
	$dx_tool     = new Tool_Diagnose_Page( $adapter, $guard, $indexer, $store );
	$dx_tool->register( $dx_registry );
	$dx_def = null;
	foreach ( $dx_registry->get_definitions() as $d ) {
		if ( 'diagnose_page' === ( $d['name'] ?? '' ) ) {
			$dx_def = $d;
			break;
		}
	}
	test_assert_true( null !== $dx_def && true === ( $dx_def['annotations']['readOnlyHint'] ?? false ), 'diagnose_page has readOnlyHint === true' );

	$res_compact = $dx_tool->handle( [ 'post_id' => 950, 'compact' => true ] );
	test_assert_true( isset( $res_compact['post'], $res_compact['meta'], $res_compact['content_dom'], $res_compact['schema'], $res_compact['links'], $res_compact['gsc'] ), 'diagnose_page compact=true returns all 6 sections' );
	test_assert_true( ! array_key_exists( 'robots', $res_compact['meta'] ), 'diagnose_page compact=true omits verbose robots array' );

	$res_full = $dx_tool->handle( [ 'post_id' => 950, 'compact' => false ] );
	test_assert_true( array_key_exists( 'robots', $res_full['meta'] ?? [] ), 'diagnose_page compact=false includes full robots array' );

	$res_filtered = $dx_tool->handle( [ 'post_id' => 950, 'include' => [ 'meta', 'schema' ] ] );
	test_assert_true( isset( $res_filtered['meta'], $res_filtered['schema'] ) && ! isset( $res_filtered['content_dom'], $res_filtered['links'], $res_filtered['gsc'] ), 'diagnose_page include=[meta,schema] returns only requested sections' );
	test_assert_same( 1, $res_filtered['schema']['entity_count'] ?? 0, 'diagnose_page reads Schema_Runtime::META_KEY overrides accurately' );

	test_assert_error_code( 'mcp_private_post_forbidden', $dx_tool->handle( [ 'post_id' => 951 ] ), 'diagnose_page blocks private posts' );
	test_assert_error_code( 'mcp_post_protected', $dx_tool->handle( [ 'post_id' => 952 ] ), 'diagnose_page blocks password-protected posts' );

	// =========================================================================
	// 3. JsonRpc_Handler: compact JSON (no JSON_PRETTY_PRINT) + unescaped Persian
	// =========================================================================
	$logger    = new Audit_Logger( $adapter, $auth );
	$resources = new MCP_Resources( $guard, $adapter, $logger );
	$rpc       = new JsonRpc_Handler( $dx_registry, $auth, $resources );
	$rpc_res   = $rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 77,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'diagnose_page',
				'arguments' => [ 'post_id' => 950, 'include' => [ 'meta' ] ],
			],
		]
	);
	$rpc_text = (string) ( $rpc_res['result']['content'][0]['text'] ?? '' );
	test_assert_true( '' !== $rpc_text && false === strpos( $rpc_text, "\n  " ), 'JsonRpc_Handler omits JSON_PRETTY_PRINT indentation' );

	$dx_persian = $rpc->handle(
		[
			'jsonrpc' => '2.0',
			'id'      => 78,
			'method'  => 'tools/call',
			'params'  => [
				'name'      => 'diagnose_page',
				'arguments' => [ 'post_id' => 950, 'include' => [ 'content_dom' ], 'compact' => false ],
			],
		]
	);
	$persian_text = (string) ( $dx_persian['result']['content'][0]['text'] ?? '' );
	test_assert_true( false !== strpos( $persian_text, 'Diagnose Target Post' ) && false === strpos( $persian_text, '\\u0' ), 'JsonRpc_Handler preserves UTF-8 without \\uXXXX escaping' );

	// =========================================================================
	// 4. Tool_Schema_Graph: dynamic get_locale() + fields schema guidance
	// =========================================================================
	$sg_registry = new Tool_Registry();
	$sg_tool     = new Tool_Schema_Graph( $guard, $logger, $adapter );
	$sg_tool->register( $sg_registry );
	$sg_def = $sg_registry->get_definitions()[0] ?? [];
	test_assert_true( true === ( $sg_def['inputSchema']['properties']['fields']['additionalProperties'] ?? false ), 'manage_schema_graph fields schema sets additionalProperties=true' );
	test_assert_true( isset( $sg_def['inputSchema']['properties']['fields']['properties']['questions'] ), 'manage_schema_graph fields schema documents FAQPage questions' );

	$GLOBALS['wp_test_locale'] = 'en_US';
	$sg_en = $sg_tool->handle(
		[
			'action'      => 'upsert_entity',
			'post_id'     => 950,
			'entity_key'  => 'course_en',
			'schema_type' => 'Course',
			'fields'      => [ 'name' => 'SEO 101', 'description' => 'Learn SEO' ],
		]
	);
	$ovr_en = Schema_Runtime::get_overrides( 950 );
	test_assert_same( 'en', $ovr_en['entities']['course_en']['inLanguage'] ?? ( $sg_en['entity']['inLanguage'] ?? '' ), 'manage_schema_graph uses en_US -> en dynamically' );

	$GLOBALS['wp_test_locale'] = 'fa_IR';
	$sg_fa = $sg_tool->handle(
		[
			'action'      => 'upsert_entity',
			'post_id'     => 950,
			'entity_key'  => 'course_fa',
			'schema_type' => 'Course',
			'fields'      => [ 'name' => 'دوره سئو', 'description' => 'آموزش کامل' ],
		]
	);
	$ovr_fa = Schema_Runtime::get_overrides( 950 );
	test_assert_same( 'fa', $ovr_fa['entities']['course_fa']['inLanguage'] ?? ( $sg_fa['entity']['inLanguage'] ?? '' ), 'manage_schema_graph uses fa_IR -> fa dynamically' );
	$GLOBALS['wp_test_locale'] = 'en_US';

	// =========================================================================
	// 5. Anti-Fake-Tool-Name & Anti-Hardcoded-RankMath Contract across all tools
	// =========================================================================
	$runtime         = \WP_SEO_MCP\boot_mcp_runtime( true );
	$all_tool_defs   = $runtime['registry']->get_definitions();
	$registered_names = array_column( $all_tool_defs, 'name' );

	$adapter_neutral_tools = [
		'audit_indexability_conflicts',
		'audit_schema_markup',
		'audit_taxonomy_archive_health',
		'manage_404_and_redirects',
		'manage_schema_graph',
		'manage_seo_controls',
	];
	foreach ( $all_tool_defs as $def ) {
		$tname = (string) ( $def['name'] ?? '' );
		if ( in_array( $tname, $adapter_neutral_tools, true ) ) {
			test_assert_true(
				false === stripos( (string) ( $def['description'] ?? '' ), 'Rank Math' ),
				"Adapter-neutral tool '{$tname}' description does not hardcode Rank Math"
			);
		}
	}

	$fake_names = [
		'redirect_manager',
		'elementor_editor',
		'media_optimization',
		'seo_sitemap_settings',
		'seo_plugin_sitemap_settings',
		'wordpress_plugins_admin',
		'wordpress_reading_settings',
		'wordpress_taxonomy_admin',
		'robots_txt_settings',
		'woocommerce_categories',
		'woocommerce_product_editor',
	];
	$tools_dir = dirname( __DIR__ ) . '/includes/tools';
	foreach ( glob( $tools_dir . '/*.php' ) ?: [] as $tool_file ) {
		$src = (string) file_get_contents( $tool_file );
		foreach ( $fake_names as $fake ) {
			test_assert_true(
				false === strpos( $src, "'" . $fake . "'" ) && false === strpos( $src, '"' . $fake . '"' ),
				basename( $tool_file ) . " contains no fake tool name '{$fake}'"
			);
		}
	}
	test_assert_true( in_array( 'diagnose_page', $registered_names, true ), 'boot_mcp_runtime() registers diagnose_page' );
}
