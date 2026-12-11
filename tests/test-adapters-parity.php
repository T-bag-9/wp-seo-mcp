<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirection_Plugin_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Adapters\Yoast_Adapter;
use WP_SEO_MCP\Adapters\Yoast_Redirect_Adapter;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;
use WP_SEO_MCP\Tools\Tool_Indexability;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_Schema;
use WP_SEO_MCP\Tools\Tool_Taxonomies;
use WP_SEO_MCP\Tools\Tool_Update_Meta;

function run_adapters_parity_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'manage_categories' => true ],
	];
	wp_set_current_user( 1 );

	$GLOBALS['wp_test_posts'][40] = new WP_Post( [ 'ID' => 40, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'parity-post', 'post_title' => 'Parity Post' ] );
	$GLOBALS['wp_test_terms'][7]  = new WP_Term( [ 'term_id' => 7, 'name' => 'News', 'slug' => 'news', 'taxonomy' => 'category', 'description' => 'Old desc', 'count' => 2 ] );

	// 1. SEO_Adapter_Interface parity across RankMath, Yoast, and Native.
	$adapters = [
		'rankmath' => new RankMath_Adapter(),
		'yoast'    => new Yoast_Adapter(),
		'native'   => new Native_Adapter(),
	];

	foreach ( $adapters as $name => $adapter ) {
		/** @var SEO_Adapter_Interface $adapter */
		test_assert_same( $name, $adapter->get_provider_name(), "Adapter name matches {$name}" );
		$caps = $adapter->get_capabilities();
		test_assert_true( ! empty( $caps['robots'] ) && ! empty( $caps['social'] ) && ! empty( $caps['taxonomy'] ), "Adapter {$name} declares robots/social/taxonomy" );

		// Meta R/W
		test_assert_true( $adapter->update_field( 40, 'title', "Title {$name}" ), "{$name} update title" );
		test_assert_true( $adapter->update_field( 40, 'description', "Desc {$name}" ), "{$name} update description" );
		test_assert_true( $adapter->update_field( 40, 'canonical', "https://example.com/{$name}/" ), "{$name} update canonical" );
		$meta = $adapter->get_meta( 40 );
		test_assert_same( "Title {$name}", $meta['title'], "{$name} get_meta title" );
		test_assert_same( "https://example.com/{$name}/", $meta['canonical'], "{$name} get_meta canonical" );

		// Robots R/W
		$directives = [ 'noindex', 'nofollow', 'noarchive' ];
		test_assert_true( $adapter->update_robots( 40, $directives ), "{$name} update_robots" );
		$read_robots = $adapter->get_robots( 40 );
		test_assert_true( in_array( 'noindex', $read_robots, true ) && in_array( 'nofollow', $read_robots, true ) && in_array( 'noarchive', $read_robots, true ), "{$name} get_robots roundtrip" );

		// Social R/W
		test_assert_true( $adapter->update_social( 40, [ 'og_title' => "OG {$name}", 'twitter_title' => "TW {$name}" ] ), "{$name} update_social" );
		$social = $adapter->get_social( 40 );
		test_assert_same( "OG {$name}", $social['og_title'], "{$name} get_social og_title" );
		test_assert_same( "TW {$name}", $social['twitter_title'], "{$name} get_social twitter_title" );

		// Taxonomy R/W
		test_assert_true( $adapter->update_term_seo( 7, 'category', [ 'seo_title' => "Cat {$name}", 'seo_description' => "CatDesc {$name}", 'robots' => [ 'noindex' ] ] ), "{$name} update_term_seo" );
		$t_seo = $adapter->get_term_seo( 7, 'category' );
		test_assert_same( "Cat {$name}", $t_seo['seo_title'] ?? '', "{$name} get_term_seo title" );
		test_assert_same( "CatDesc {$name}", $t_seo['seo_description'] ?? '', "{$name} get_term_seo desc" );
		test_assert_same( [ 'noindex' ], $t_seo['robots'] ?? [], "{$name} get_term_seo robots" );
	}

	// Verify Yoast exact underlying meta & option storage.
	test_assert_same( '1', (string) get_post_meta( 40, '_yoast_wpseo_meta-robots-noindex', true ), 'Yoast stores noindex=1' );
	test_assert_same( '1', (string) get_post_meta( 40, '_yoast_wpseo_meta-robots-nofollow', true ), 'Yoast stores nofollow=1' );
	test_assert_same( 'noarchive', (string) get_post_meta( 40, '_yoast_wpseo_meta-robots-adv', true ), 'Yoast stores adv=noarchive' );
	$yoast_tax = get_option( 'wpseo_taxonomy_meta', [] );
	test_assert_same( 'Cat yoast', $yoast_tax['category'][7]['wpseo_title'] ?? '', 'Yoast stores taxonomy title in wpseo_taxonomy_meta' );

	// Verify Yoast sitemap exclusions & post schema audit via tools.
	update_option( 'wpseo_xml', [ 'excluded-posts' => '40,99' ] );
	update_post_meta( 40, '_yoast_wpseo_schema_page_type', 'FAQPage' );
	$guard = new Guard();
	$idx_tool = new Tool_Indexability( $guard, $adapters['yoast'] );
	$idx_res  = $idx_tool->handle( [] );
	// Post 40 is noindex + custom canonical => noindex_with_canonical_conflict, AND excluded from Yoast sitemap => NO sitemap finding!
	$idx_issues = array_column( $idx_res['findings'] ?? [], 'issue' );
	test_assert_true( in_array( 'noindex_with_canonical_conflict', $idx_issues, true ), 'Tool_Indexability detects Yoast noindex+canonical conflict' );
	test_assert_true( ! in_array( 'noindex_not_excluded_from_sitemap', $idx_issues, true ), 'Tool_Indexability respects Yoast wpseo_xml excluded-posts' );

	$schema_tool = new Tool_Schema( $guard, $adapters['yoast'] );
	$sch_res     = $schema_tool->handle( [ 'post_id' => 40 ] );
	test_assert_same( 1, $sch_res['summary']['posts_with_schema'] ?? 0, 'Tool_Schema reads Yoast page schema type' );
	test_assert_same( 0, $sch_res['summary']['findings_count'] ?? -1, 'Tool_Schema does not flag dynamic Yoast FAQPage as incomplete_schema_markup' );

	$tax_tool = new Tool_Taxonomies( $guard, $adapters['yoast'] );
	$tax_res  = $tax_tool->handle( [ 'taxonomy' => 'category' ] );
	$tax_issues = array_column( $tax_res['findings'] ?? [], 'issue' );
	test_assert_true( ! in_array( 'missing_taxonomy_seo_meta', $tax_issues, true ), 'Tool_Taxonomies reads Yoast taxonomy SEO meta' );

	// 2. Native_Adapter frontend hooks only register when Native_Adapter::register_frontend_hooks() is called.
	$GLOBALS['wp_test_actions'] = [];
	$GLOBALS['wp_test_filters'] = [];
	$adapters['rankmath']->register_frontend_hooks();
	$adapters['yoast']->register_frontend_hooks();
	test_assert_same( 0, count( $GLOBALS['wp_test_actions'] ) + count( $GLOBALS['wp_test_filters'] ), 'RankMath/Yoast adapters register zero frontend hooks' );

	$adapters['native']->register_frontend_hooks();
	test_assert_true( ! empty( $GLOBALS['wp_test_actions']['wp_head'] ) && ! empty( $GLOBALS['wp_test_filters']['wp_robots'] ) && ! empty( $GLOBALS['wp_test_filters']['get_canonical_url'] ), 'Native_Adapter registers wp_head, wp_robots, and get_canonical_url hooks' );

	test_assert_same( 'https://example.com/native/', $adapters['native']->filter_canonical_url( 'https://example.com/default/', $GLOBALS['wp_test_posts'][40] ), 'Native_Adapter filter_canonical_url returns custom canonical' );

	$GLOBALS['wp_test_queried_post_id'] = 40;
	ob_start();
	$adapters['native']->render_head_tags();
	$head_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $head_html, '<meta name="description" content="Desc native" />' ), 'Native_Adapter outputs meta description in wp_head' );
	test_assert_true( false !== strpos( $head_html, '<link rel="canonical" href="https://example.com/native/" />' ), 'Native_Adapter outputs canonical in wp_head when rel_canonical absent' );
	test_assert_true( false !== strpos( $head_html, 'property="og:title" content="OG native"' ), 'Native_Adapter outputs og:title in wp_head' );

	// Simulate core rel_canonical hooked on wp_head -> render_head_tags must NOT print a duplicate <link rel="canonical">.
	add_action( 'wp_head', 'rel_canonical', 10 );
	ob_start();
	$adapters['native']->render_head_tags();
	$head_html_no_dup = (string) ob_get_clean();
	test_assert_true( false === strpos( $head_html_no_dup, '<link rel="canonical"' ), 'Native_Adapter avoids duplicate canonical when rel_canonical is active' );

	$robots_out = $adapters['native']->filter_wp_robots( [ 'index' => true, 'follow' => true ] );
	test_assert_true( ! empty( $robots_out['noindex'] ) && empty( $robots_out['index'] ), 'Native_Adapter filter_wp_robots applies noindex' );

	// 3. Schema_Runtime multi-provider tests.
	Schema_Runtime::save_overrides( 40, [
		'disabled_types' => [ 'Article', 'WebSite' ],
		'disabled_ids'   => [],
		'entities'       => [ 'faq' => [ '@type' => 'FAQPage', 'mainEntity' => [] ] ],
	] );
	$yoast_runtime = new Schema_Runtime( 'yoast' );
	$yoast_graph   = $yoast_runtime->filter_yoast_graph( [
		0 => [ '@type' => 'WebSite', '@id' => '#website' ],
		1 => [ '@type' => 'Article', '@id' => '#article' ],
	] );
	test_assert_same( [ 0, 1 ], array_keys( $yoast_graph ), 'Schema_Runtime Yoast returns sequential list keys' );
	test_assert_same( 'WebSite', $yoast_graph[0]['@type'] ?? '', 'Schema_Runtime Yoast protects WebSite' );
	test_assert_same( 'FAQPage', $yoast_graph[1]['@type'] ?? '', 'Schema_Runtime Yoast appends custom entity' );

	$native_runtime = new Schema_Runtime( 'native' );
	ob_start();
	$native_runtime->render_native_json_ld();
	$native_jsonld = (string) ob_get_clean();
	test_assert_true( false !== strpos( $native_jsonld, 'application/ld+json' ) && false !== strpos( $native_jsonld, 'FAQPage' ), 'Schema_Runtime Native outputs JSON-LD script in wp_head' );

	// 4. Redirect_Adapter parity across RankMath, Redirection, Yoast Premium, and Null.
	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	// RankMath_Redirect_Adapter
	$rm_redir = new RankMath_Redirect_Adapter();
	$rm_id    = $rm_redir->insert_redirect( [ 'source_uri' => '/rm-old', 'target_url' => 'https://example.com/rm-new', 'header_code' => 301 ] );
	test_assert_true( is_int( $rm_id ) && $rm_id > 0, 'RankMath_Redirect_Adapter inserts redirect' );
	test_assert_true( $rm_redir->redirect_exists( '/rm-old' ), 'RankMath_Redirect_Adapter detects redirect_exists' );
	test_assert_true( $rm_redir->rollback_redirect( (string) $rm_id ), 'RankMath_Redirect_Adapter rolls back redirect' );

	// Redirection_Plugin_Adapter
	$red_redir = new Redirection_Plugin_Adapter();
	$red_id    = $red_redir->insert_redirect( [ 'source_uri' => '/red-old', 'target_url' => 'https://example.com/red-new', 'header_code' => 301 ] );
	test_assert_true( is_int( $red_id ) && $red_id > 0, 'Redirection_Plugin_Adapter inserts redirect' );
	test_assert_true( $red_redir->redirect_exists( '/red-old' ), 'Redirection_Plugin_Adapter detects redirect_exists' );
	test_assert_true( $red_redir->rollback_redirect( (string) $red_id ), 'Redirection_Plugin_Adapter rolls back redirect' );

	// Yoast_Redirect_Adapter via Tool_Redirects + Audit_Logger
	update_option( 'wpseo-premium-redirects-base', [
		[ 'origin' => 'loop-a', 'url' => '/loop-b', 'type' => 301, 'format' => 'plain' ],
	] );
	$yoast_redir = new Yoast_Redirect_Adapter();
	$logger_y    = new Audit_Logger( $adapters['yoast'], null, $yoast_redir );
	$tool_redir  = new Tool_Redirects( $guard, $logger_y, $yoast_redir );

	$loop_err = $tool_redir->handle( [ 'action' => 'propose_redirect', 'source_uri' => '/loop-b', 'target_url' => '/loop-a' ] );
	test_assert_error_code( 'mcp_redirect_loop_detected', $loop_err, 'Tool_Redirects detects loop on Yoast_Redirect_Adapter' );

	$y_prop = $tool_redir->handle( [ 'action' => 'propose_redirect', 'source_uri' => '/yoast-old', 'target_url' => 'https://example.com/yoast-new' ] );
	test_assert_same( 'applied', $y_prop['status'] ?? '', 'Tool_Redirects applies via Yoast_Redirect_Adapter' );
	test_assert_true( $yoast_redir->redirect_exists( '/yoast-old' ), 'Yoast_Redirect_Adapter stores new rule' );
	test_assert_true( true === $logger_y->rollback( (int) $y_prop['log_id'] ), 'Audit_Logger rolls back Yoast redirect' );
	test_assert_true( ! $yoast_redir->redirect_exists( '/yoast-old' ), 'Yoast redirect removed after rollback' );

	// Null_Redirect_Adapter
	$null_redir = new Null_Redirect_Adapter();
	test_assert_error_code( 'mcp_no_redirect_provider', $null_redir->insert_redirect( [ 'source_uri' => '/a', 'target_url' => '/b', 'header_code' => 301 ] ), 'Null_Redirect_Adapter returns clear WP_Error' );

	// 5. Verify 4 Step-1 code-review fixes:
	// 5a. db_version autoload is true (verified by calling maybe_upgrade_db).
	\WP_SEO_MCP\maybe_upgrade_db();
	test_assert_same( WP_SEO_MCP_DB_VERSION, get_option( 'wp_seo_mcp_db_version' ), 'wp_seo_mcp_db_version set' );

	// 5b. Write token implicitly satisfies read_only scope on hybrid tools.
	$auth = new Auth();
	$auth->set_client_context( 'tok_writer', [ 'meta_write' ] );
	test_assert_true( $auth->current_token_has_scope( 'read_only' ), 'meta_write token implicitly satisfies read_only scope' );
	test_assert_true( ! $auth->current_token_has_scope( 'technical_admin' ), 'meta_write token does not grant technical_admin' );

	// 5c. before_after rejects term: and redirect: log entries, and skips newer term:seo when querying by post_id.
	$GLOBALS['wp_test_posts'][7] = new WP_Post( [ 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'post-seven', 'post_title' => 'Post 7' ] );
	$GLOBALS['wpdb']->insert(
		$logger_y->get_table_name(),
		[
			'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 20 * 86400 ) ),
			'user_id'    => 1,
			'tool_name'  => 'update_seo_metadata',
			'post_id'    => 7,
			'field_key'  => 'seo:title',
			'old_value'  => 'Old',
			'new_value'  => 'New',
			'status'     => Audit_Logger::STATUS_APPLIED,
		]
	);
	$post7_log_id = (int) $GLOBALS['wpdb']->insert_id;

	$GLOBALS['wpdb']->insert(
		$logger_y->get_table_name(),
		[
			'created_at' => current_time( 'mysql' ),
			'user_id'    => 1,
			'tool_name'  => 'manage_seo_controls',
			'post_id'    => 7,
			'field_key'  => 'term:seo',
			'old_value'  => '{}',
			'new_value'  => '{}',
			'status'     => Audit_Logger::STATUS_APPLIED,
		]
	);
	$term_log_id = (int) $GLOBALS['wpdb']->insert_id;
	$mock_gsc    = new class extends GSC_Client {
		public function is_configured(): bool { return true; }
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			return [ [ 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 5.0 ] ];
		}
	};
	$gsc_opp = new Tool_GSC_Opportunities( $mock_gsc, $logger_y );
	test_assert_error_code( 'mcp_unsupported_log_for_before_after', $gsc_opp->handle( [ 'action' => 'before_after', 'log_id' => $term_log_id ] ), 'before_after rejects term:seo log entry' );
	$by_post_res = $gsc_opp->handle( [ 'action' => 'before_after', 'post_id' => 7, 'window_days' => 14 ] );
	test_assert_same( 'ready', $by_post_res['status'] ?? '', 'before_after(post_id) succeeds by skipping newer term:seo row' );
	test_assert_same( $post7_log_id, $by_post_res['log_id'] ?? 0, 'before_after(post_id) picks actual post-level log_id' );

	// 5d. Tool_Update_Meta respects _edit_lock.
	update_post_meta( 40, '_edit_lock', time() . ':99' );
	$meta_tool = new Tool_Update_Meta( $guard, $adapters['native'], $logger_y );
	test_assert_error_code( 'mcp_post_locked', $meta_tool->handle( [ 'post_id' => 40, 'title' => 'Locked' ] ), 'Tool_Update_Meta blocks locked post' );
	delete_post_meta( 40, '_edit_lock' );
}
