<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Internal_Links;

function run_content_indexer_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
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

	// 1. ZWNJ & Persian normalization (no UTF-8 byte corruption on trailing ی).
	$tokens = Content_Indexer::tokenize_frequencies( 'کلاس‌های زبان انگليسي و آموزش كودكان می‌شود' );
	test_assert_true( isset( $tokens['کلاس‌های'] ), 'Tokenizer preserves internal ZWNJ in کلاس‌های' );
	test_assert_true( isset( $tokens['انگلیسی'] ), 'Tokenizer normalizes ي to ی without corrupting trailing byte' );
	test_assert_true( isset( $tokens['کودکان'] ), 'Tokenizer normalizes ك to ک' );
	test_assert_true( ! isset( $tokens['و'] ) && ! isset( $tokens['می‌شود'] ), 'Tokenizer removes Persian stop words' );
	$all_valid_utf8 = true;
	foreach ( array_keys( $tokens ) as $tk ) {
		if ( 1 !== preg_match( '//u', (string) $tk ) ) {
			$all_valid_utf8 = false;
			break;
		}
	}
	test_assert_true( $all_valid_utf8, 'All normalized tokens are valid UTF-8' );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_idx', [ 'read_only' ] );
	$guard   = new Guard( $auth );
	$indexer = new Content_Indexer( $guard, $adapter );
	$tool    = new Tool_Internal_Links( $guard, $indexer );

	// 2. Unified 3-editor extraction (Classic, Gutenberg, Elementor + Persian slug target).
	$GLOBALS['wp_test_posts'][401] = new WP_Post(
		[
			'ID'                => 401,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_name'         => 'دوره',
			'post_title'        => 'دوره جامع سئو',
			'post_content'      => '<p>توضیحات دوره جامع.</p>',
			'post_modified_gmt' => '2026-12-01 10:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][402] = new WP_Post(
		[
			'ID'                => 402,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_name'         => 'classic-post',
			'post_title'        => 'Classic SEO Post',
			'post_content'      => '<p>Read our <a href="/دوره/">course</a> guide today.</p>',
			'post_modified_gmt' => '2026-12-01 10:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][403] = new WP_Post(
		[
			'ID'                => 403,
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_name'         => 'gutenberg-post',
			'post_title'        => 'Gutenberg Post',
			'post_content'      => '<!-- wp:heading --><h2>Intro</h2><!-- /wp:heading --><!-- wp:paragraph --><p>See <a href="https://example.com/classic-post/">classic post</a>.</p><!-- /wp:paragraph -->',
			'post_modified_gmt' => '2026-12-01 10:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][404] = new WP_Post(
		[
			'ID'                => 404,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_name'         => 'elementor-page',
			'post_title'        => 'Elementor Landing',
			'post_content'      => '',
			'post_modified_gmt' => '2026-12-01 10:00:00',
		]
	);
	update_post_meta( 404, '_elementor_edit_mode', 'builder' );
	update_post_meta(
		404,
		'_elementor_data',
		wp_slash(
			(string) wp_json_encode(
				[
					[
						'id'         => 'el_h1',
						'elType'     => 'widget',
						'widgetType' => 'heading',
						'settings'   => [ 'title' => 'Elementor Hero Heading' ],
					],
					[
						'id'       => 'el_eh',
						'elType'   => 'e-heading',
						'settings' => [ 'title' => [ '$$type' => 'html-v3', 'value' => [ 'content' => [ '$$type' => 'string', 'value' => 'Atomic Subheading' ] ] ] ],
					],
					[
						'id'         => 'el_btn',
						'elType'     => 'widget',
						'widgetType' => 'button',
						'settings'   => [
							'text' => 'Enroll Course',
							'link' => [ 'url' => '/%d8%af%d9%88%d8%b1%d9%87/' ],
						],
					],
					[
						'id'         => 'el_txt',
						'elType'     => 'widget',
						'widgetType' => 'text-editor',
						'settings'   => [ 'editor' => '<p>Check <a href="https://example.com/elementor-page/">self link</a> and <a href="https://example.com/gutenberg-post/">gutenberg</a>.</p>' ],
					],
				],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		)
	);

	$r_classic = $indexer->index_post( $GLOBALS['wp_test_posts'][402] );
	$r_gb      = $indexer->index_post( $GLOBALS['wp_test_posts'][403] );
	$r_el      = $indexer->index_post( $GLOBALS['wp_test_posts'][404] );

	test_assert_same( 'indexed', $r_classic['status'], 'Classic post indexed' );
	test_assert_same( 'classic', $r_classic['editor_type'], 'Classic post editor_type=classic' );
	test_assert_same( 'gutenberg', $r_gb['editor_type'], 'Gutenberg post editor_type=gutenberg' );
	test_assert_same( 'elementor', $r_el['editor_type'], 'Elementor page editor_type=elementor' );
	test_assert_true( $r_el['word_count'] > 0, 'Elementor page word_count > 0' );

	$el_row   = $indexer->get_row( 404 );
	$el_links = json_decode( (string) ( $el_row['outbound_links_json'] ?? '[]' ), true );
	$el_paths = array_column( is_array( $el_links ) ? $el_links : [], 'path' );
	test_assert_true( in_array( '/دوره', $el_paths, true ), 'Elementor button encoded Persian slug normalized to /دوره' );
	test_assert_true( ! in_array( '/elementor-page', $el_paths, true ), 'Elementor self-link excluded from outbound_links_json' );

	// 3. Skip Unchanged & Force Reindex.
	$r_skip = $indexer->index_post( $GLOBALS['wp_test_posts'][404], false );
	test_assert_same( 'skipped_unchanged', $r_skip['status'], 'Second index_post without changes returns skipped_unchanged' );

	$r_force = $indexer->index_post( $GLOBALS['wp_test_posts'][404], true );
	test_assert_same( 'updated', $r_force['status'], 'index_post with force=true returns updated' );

	// 4. on_save_post (draft deletes row) and on_delete_post.
	$GLOBALS['wp_test_posts'][402]->post_status = 'draft';
	$indexer->on_save_post( 402, $GLOBALS['wp_test_posts'][402] );
	test_assert_same( null, $indexer->get_row( 402 ), 'on_save_post removes post from index when changed to draft' );
	$GLOBALS['wp_test_posts'][402]->post_status = 'publish';

	$indexer->on_delete_post( 403 );
	test_assert_same( null, $indexer->get_row( 403 ), 'on_delete_post removes deleted post from index' );

	// 5. index_batch with cursor + analyze_internal_links graph from unified index + index_status.
	$b1 = $tool->handle( [ 'action' => 'index_batch', 'cursor' => 1, 'batch_size' => 2 ] );
	test_assert_same( 1, $b1['cursor_processed'] ?? 0, 'index_batch processes cursor=1' );
	test_assert_same( 2, $b1['next_cursor'] ?? 0, 'index_batch returns next_cursor=2' );
	test_assert_same( false, $b1['completed'] ?? true, 'index_batch page 1 not completed yet' );

	$b2 = $tool->handle( [ 'action' => 'index_batch', 'cursor' => 2, 'batch_size' => 2 ] );
	test_assert_true( array_key_exists( 'next_cursor', $b2 ) && null === $b2['next_cursor'], 'index_batch page 2 returns next_cursor=null' );
	test_assert_same( true, $b2['completed'] ?? false, 'index_batch page 2 marks completed=true' );

	$graph = $tool->handle( [] ); // No action -> backward compatible default 'graph'.
	test_assert_same( 'unified_index', $graph['index_source'] ?? '', 'Default analyze_internal_links uses unified_index when populated' );
	$orphan_ids = array_column( $graph['orphan_pages'] ?? [], 'id' );
	test_assert_true( ! in_array( 401, $orphan_ids, true ), 'Target page 401 linked from Elementor button is NOT reported as orphan' );

	$node_401 = null;
	foreach ( $graph['link_graph'] ?? [] as $n ) {
		if ( 401 === (int) ( $n['id'] ?? 0 ) ) {
			$node_401 = $n;
			break;
		}
	}
	test_assert_true( null !== $node_401 && (int) $node_401['inbound_count'] >= 1, 'Target page 401 has inbound_count >= 1 from Elementor/Classic links' );

	$status = $tool->handle( [ 'action' => 'index_status' ] );
	test_assert_same( 100.0, $status['coverage_percent'] ?? 0.0, 'index_status reports 100.0% coverage' );

	// 6. maybe_upgrade_db() upgrades wp_seo_mcp_db_version to 1.6.0 and emits seo_mcp_index DDL.
	update_option( 'wp_seo_mcp_db_version', '1.5.0' );
	$GLOBALS['wpdb']->last_ddl = [];
	\WP_SEO_MCP\maybe_upgrade_db();
	test_assert_same( WP_SEO_MCP_DB_VERSION, get_option( 'wp_seo_mcp_db_version' ), 'maybe_upgrade_db() updates wp_seo_mcp_db_version to current DB version' );
	$ddl_joined = implode( "\n", $GLOBALS['wpdb']->last_ddl );
	test_assert_true( false !== strpos( $ddl_joined, 'seo_mcp_index' ), 'maybe_upgrade_db() runs dbDelta DDL for seo_mcp_index' );
}
