<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Diagnose_Page;
use WP_SEO_MCP\Tools\Tool_Indexability;
use WP_SEO_MCP\Tools\Tool_Internal_Links;

function run_wave11a_site_architecture_graph_tests(): void {
	wp_seo_mcp_test_reset();

	// =========================================================================
	// 1. DB 2.2.0 Schema Upgrade & New Architecture Columns
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_DB_VERSION, '2.2.0', '>=' ), '11A.1: WP_SEO_MCP_DB_VERSION >= 2.2.0' );

	$GLOBALS['wpdb']->last_ddl = [];
	\WP_SEO_MCP\activate_plugin();
	$ddl = implode( "\n", $GLOBALS['wpdb']->last_ddl );
	foreach ( [ 'click_depth', 'inbound_count', 'canonical_state', 'canonical_target', 'redirect_hops', 'in_sitemap' ] as $col ) {
		test_assert_true( false !== strpos( $ddl, $col ), "11A.2: seo_mcp_index DDL contains column '{$col}'" );
	}

	// =========================================================================
	// 2. Setup Site Graph + Mock Redirect Adapter
	// =========================================================================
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
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		],
		false
	);
	update_option( 'page_on_front', 11001, false );

	$mock_redir = new class implements Redirect_Adapter_Interface {
		public array $rules = [];
		public function get_provider_name(): string { return 'mock_arch_redir'; }
		public function supports_404_logs(): bool { return false; }
		public function get_404_logs( int $limit ): array { return []; }
		public function supports_redirects(): bool { return true; }
		public function get_active_redirects( int $limit = 200 ): array { return $this->rules; }
		public function redirect_exists( string $source_uri ): bool {
			$norm = '/' . trim( $source_uri, '/' );
			foreach ( $this->rules as $r ) {
				foreach ( (array) ( $r['patterns'] ?? [] ) as $pat ) {
					if ( '/' . trim( (string) $pat, '/' ) === $norm ) {
						return true;
					}
				}
			}
			return false;
		}
		public function insert_redirect( array $payload ) { return 'r1'; }
		public function rollback_redirect( string $redirect_ref ): bool { return true; }
	};

	$mock_redir->rules = [
		[ 'id' => '1', 'patterns' => [ '/old-promo/' ], 'url_to' => '/hub/', 'header_code' => 301 ],
		[ 'id' => '2', 'patterns' => [ '/redir-live/' ], 'url_to' => '/hub/', 'header_code' => 301 ],
		[ 'id' => '3', 'patterns' => [ '/chain-a/' ], 'url_to' => '/chain-b/', 'header_code' => 301 ],
		[ 'id' => '4', 'patterns' => [ '/chain-b/' ], 'url_to' => '/hub/', 'header_code' => 301 ],
		[ 'id' => '5', 'patterns' => [ '/loop-a/' ], 'url_to' => '/loop-b/', 'header_code' => 301 ],
		[ 'id' => '6', 'patterns' => [ '/loop-b/' ], 'url_to' => '/loop-a/', 'header_code' => 301 ],
	];

	// Graph topology:
	// 11001 (Home, depth 0) -> 11002 (/hub/, depth 1), 11005 (/shortcut/, depth 1)
	// 11002 (/hub/, depth 1) -> 11003 (/دوره-ها/, depth 2) + link to redirected /old-promo/
	// 11003 (/دوره-ها/, depth 2) -> 11004 (/level-3/, depth 3)
	// 11004 (/level-3/, depth 3) -> 11006 (/deep-leaf/, depth 4)
	// 11005 (/shortcut/, depth 1) -> 11003 (/دوره-ها/, depth 2)
	// 11006 (/deep-leaf/, depth 4) -> no outbound (deep page >= 4, dependent solely on 11004)
	// 11007 (/orphan-page/, depth -1, unreachable)
	// 11008 (/redir-live/) -> live page with 1-hop redirect
	// 11009 (/chain-a/) -> live page with 2-hop redirect chain
	// 11010 (/loop-a/) -> live page with redirect loop (255)
	// 11011 (/noindex-target/) -> noindex page
	// 11012 (/bad-canon-page/) -> canonical points to /noindex-target/ (critical conflict)
	// 11013 (/redir-canon-page/) -> canonical points to /redir-live/ (high conflict)
	$posts_spec = [
		11001 => [ 'page', 'home', 'خانه', '<p><a href="/hub/">هاب</a> و <a href="/shortcut/">میانبر</a></p>' ],
		11002 => [ 'page', 'hub', 'هاب اصلی', '<p><a href="/دوره-ها/">دوره‌ها</a> و <a href="/old-promo/">تخفیف قدیم</a></p>' ],
		11003 => [ 'page', 'دوره-ها', 'دوره‌های کلام', '<p><a href="/level-3/">سطح سوم</a></p>' ],
		11004 => [ 'post', 'level-3', 'مقاله سطح ۳', '<p><a href="/deep-leaf/">برگ عمیق</a></p>' ],
		11005 => [ 'post', 'shortcut', 'میانبر', '<p><a href="/%d8%af%d9%88%d8%b1%d9%87-%d9%87%d8%a7/">دوره‌ها</a></p>' ],
		11006 => [ 'post', 'deep-leaf', 'صفحه عمیق سطح ۴', '<p>محتوای تخصصی سطح چهارم که فقط از سطح ۳ لینک دارد.</p>' ],
		11007 => [ 'post', 'orphan-page', 'صفحه یتیم بدون لینک', '<p>بدون هیچ لینک ورودی از صفحه خانه.</p>' ],
		11008 => [ 'post', 'redir-live', 'صفحه زنده ریدایرکت‌شده', '<p>ریدایرکت مستقیم روی صفحه زنده.</p>' ],
		11009 => [ 'post', 'chain-a', 'صفحه زنجیره ریدایرکت', '<p>زنجیره ریدایرکت دوپله.</p>' ],
		11010 => [ 'post', 'loop-a', 'صفحه حلقه ریدایرکت', '<p>حلقه بی‌نهایت ریدایرکت.</p>' ],
		11011 => [ 'post', 'noindex-target', 'مقصد نوایندکس', '<p>این صفحه noindex است.</p>' ],
		11012 => [ 'post', 'bad-canon-page', 'کنونیکال به نوایندکس', '<p>متن نمونه.</p>' ],
		11013 => [ 'post', 'redir-canon-page', 'کنونیکال به ریدایرکت', '<p>متن نمونه.</p>' ],
	];

	foreach ( $posts_spec as $pid => [ $ptype, $slug, $title, $content ] ) {
		$GLOBALS['wp_test_posts'][ $pid ] = new WP_Post(
			[
				'ID'                => $pid,
				'post_type'         => $ptype,
				'post_status'       => 'publish',
				'post_name'         => $slug,
				'post_title'        => $title,
				'post_content'      => $content,
				'post_modified_gmt' => '2026-12-10 10:00:00',
			]
		);
	}

	$adapter = new Native_Adapter();
	$adapter->update_robots( 11011, [ 'noindex', 'follow' ] );
	$adapter->update_field( 11012, 'canonical', 'https://example.com/noindex-target/' );
	$adapter->update_field( 11013, 'canonical', 'https://example.com/redir-live/' );

	$auth = new Auth();
	$auth->set_client_context( 'tok_11a', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard   = new Guard( $auth );
	$indexer = new Content_Indexer( $guard, $adapter, $mock_redir );

	$batch = $indexer->index_batch( 1, 40, true );
	test_assert_same( 13, (int) $batch['batch_indexed'], '11A.3: Indexed all 13 test posts into unified index' );

	// Verify canonical_state classification during indexing
	$row_11012 = $indexer->get_row( 11012 );
	test_assert_same( 'custom_same_site', $row_11012['canonical_state'] ?? '', '11A.4: Classifies same-site custom canonical as custom_same_site' );
	test_assert_same( '/noindex-target', $row_11012['canonical_target'] ?? '', '11A.5: Stores normalized canonical_target path' );

	// =========================================================================
	// 3. BFS Architecture Graph Computation (click_depth, Redirects, Sitemap)
	// =========================================================================
	$graph = $indexer->rebuild_architecture_graph( [ 'deep_threshold' => 4, 'persist' => true ] );
	test_assert_same( 'static_front_page', $graph['root_strategy'] ?? '', '11A.6: Resolves static_front_page BFS root strategy' );
	test_assert_same( [ 11001 ], $graph['root_post_ids'] ?? [], '11A.7: Uses page_on_front=11001 as root seed' );
	test_assert_same( 0, (int) ( $graph['nodes'][11001]['click_depth'] ?? -9 ), '11A.8: Home page click_depth = 0' );
	test_assert_same( 1, (int) ( $graph['nodes'][11002]['click_depth'] ?? -9 ), '11A.9: Hub page click_depth = 1' );
	test_assert_same( 2, (int) ( $graph['nodes'][11003]['click_depth'] ?? -9 ), '11A.10: Persian slug page (/دوره-ها) click_depth = 2' );
	test_assert_same( 3, (int) ( $graph['nodes'][11004]['click_depth'] ?? -9 ), '11A.11: Level 3 page click_depth = 3' );
	test_assert_same( 4, (int) ( $graph['nodes'][11006]['click_depth'] ?? -9 ), '11A.12: Deep leaf page click_depth = 4' );
	test_assert_same( -1, (int) ( $graph['nodes'][11007]['click_depth'] ?? 0 ), '11A.13: Orphan page click_depth = -1 (unreachable)' );
	test_assert_same( 4, (int) ( $graph['max_depth'] ?? -1 ), '11A.14: max_depth = 4' );
	test_assert_same( 1, (int) ( $graph['deep_pages_count'] ?? 0 ), '11A.15: Counts 1 deep page (>= 4 clicks)' );

	// Redirect hops, chains, loops & links pointing to redirected paths
	test_assert_same( 1, (int) ( $graph['nodes'][11008]['redirect_hops'] ?? 0 ), '11A.16: Direct live page redirect has redirect_hops=1' );
	test_assert_same( 2, (int) ( $graph['nodes'][11009]['redirect_hops'] ?? 0 ), '11A.17: 2-hop redirect chain has redirect_hops=2' );
	test_assert_same( Content_Indexer::REDIRECT_LOOP_HOPS, (int) ( $graph['nodes'][11010]['redirect_hops'] ?? 0 ), '11A.18: Redirect loop flagged with REDIRECT_LOOP_HOPS (255)' );
	test_assert_same( 1, (int) ( $graph['redirect_chains_count'] ?? 0 ), '11A.19: Counts 1 redirect chain' );
	test_assert_same( 1, (int) ( $graph['redirect_loops_count'] ?? 0 ), '11A.20: Counts 1 redirect loop' );
	test_assert_same( 1, (int) ( $graph['links_to_redirects_count'] ?? 0 ), '11A.21: Detects internal link from Hub to redirected /old-promo/' );

	// Verify DB persistence via get_post_architecture()
	$arch_11006 = $indexer->get_post_architecture( 11006 );
	test_assert_same( 4, (int) ( $arch_11006['click_depth'] ?? -1 ), '11A.22: Persisted click_depth=4 read back via get_post_architecture' );
	test_assert_same( 1, (int) ( $arch_11006['inbound_count'] ?? 0 ), '11A.23: Persisted inbound_count=1 read back via get_post_architecture' );

	// Sitemap URL reconciliation
	$smap_graph = $indexer->rebuild_architecture_graph(
		[
			'sitemap_urls' => [ 'https://example.com/home/', 'https://example.com/hub/' ],
			'persist'      => true,
		]
	);
	test_assert_same( 1, (int) ( $smap_graph['nodes'][11001]['in_sitemap'] ?? -1 ), '11A.24: Sitemap reconciliation marks included URL in_sitemap=1' );
	test_assert_same( 0, (int) ( $smap_graph['nodes'][11006]['in_sitemap'] ?? -1 ), '11A.25: Sitemap reconciliation marks missing URL in_sitemap=0' );

	// Restore default sitemap flags
	$indexer->rebuild_architecture_graph( [ 'persist' => true ] );

	// =========================================================================
	// 4. Tool_Internal_Links (architecture_graph + enriched graph)
	// =========================================================================
	$links_tool = new Tool_Internal_Links( $guard, $indexer );
	$arch_res   = $links_tool->handle( [ 'action' => 'architecture_graph', 'deep_threshold' => 4 ] );
	$arch_issues = array_column( (array) ( $arch_res['findings'] ?? [] ), 'issue' );
	test_assert_same( 'architecture_graph', $arch_res['action'] ?? '', '11A.26: Tool_Internal_Links action=architecture_graph succeeds' );
	test_assert_true( in_array( 'deep_click_depth', $arch_issues, true ), '11A.27: Emits deep_click_depth finding' );
	test_assert_true( in_array( 'unreachable_from_homepage', $arch_issues, true ), '11A.28: Emits unreachable_from_homepage finding' );
	test_assert_true( in_array( 'live_page_redirect_loop', $arch_issues, true ), '11A.29: Emits critical live_page_redirect_loop finding' );
	test_assert_true( in_array( 'live_page_redirect_chain', $arch_issues, true ), '11A.30: Emits live_page_redirect_chain finding' );
	test_assert_true( in_array( 'internal_links_to_redirected_urls', $arch_issues, true ), '11A.31: Emits internal_links_to_redirected_urls finding' );

	// Backward-compatible default action=graph now includes click_depth on nodes
	$std_graph  = $links_tool->handle( [ 'action' => 'graph' ] );
	$found_11006 = null;
	foreach ( (array) ( $std_graph['link_graph'] ?? [] ) as $gn ) {
		if ( 11006 === (int) ( $gn['id'] ?? 0 ) ) {
			$found_11006 = $gn;
			break;
		}
	}
	test_assert_same( 4, (int) ( $found_11006['click_depth'] ?? -1 ), '11A.32: Default action=graph enriches nodes with click_depth=4' );

	// =========================================================================
	// 5. Tool_Indexability Cross-Graph Conflict Detection
	// =========================================================================
	$idx_tool   = new Tool_Indexability( $guard, $adapter, $indexer, $mock_redir );
	$idx_res    = $idx_tool->handle( [ 'limit' => 50, 'include_architecture' => true ] );
	$idx_issues = array_column( (array) ( $idx_res['findings'] ?? [] ), 'issue' );
	test_assert_true( isset( $idx_res['summary']['architecture_summary'] ), '11A.33: Tool_Indexability includes architecture_summary in summary' );
	test_assert_true( in_array( 'canonical_points_to_noindex', $idx_issues, true ), '11A.34: Detects canonical_points_to_noindex (critical)' );
	test_assert_true( in_array( 'canonical_points_to_redirect', $idx_issues, true ), '11A.35: Detects canonical_points_to_redirect (high)' );
	test_assert_true( in_array( 'live_page_redirect_conflict', $idx_issues, true ), '11A.36: Detects live_page_redirect_conflict' );
	test_assert_true( in_array( 'unreachable_indexable_page', $idx_issues, true ), '11A.37: Detects unreachable_indexable_page' );

	// =========================================================================
	// 6. Preflight_Analyzer & Tool_Diagnose_Page Architecture Awareness
	// =========================================================================
	$preflight = new Preflight_Analyzer( $adapter, $guard, $indexer, null, $mock_redir );

	// Homepage noindex -> critical risk & click_depth=0 warning
	$pf_home = $preflight->analyze_url_impact( 11001, '', 'noindex' );
	test_assert_same( 'critical', $pf_home['impact_risk'] ?? '', '11A.38: Preflight escalates homepage (click_depth=0) noindex to critical risk' );
	test_assert_same( 0, (int) ( $pf_home['architecture']['click_depth'] ?? -1 ), '11A.39: Preflight exposes architecture.click_depth=0' );

	// Hub page 11004 redirect -> detects dependent_children=1 (11006 relies solely on 11004)
	$pf_hub = $preflight->analyze_url_impact( 11004, '', 'redirect' );
	test_assert_same( 1, (int) ( $pf_hub['architecture']['dependent_children'] ?? 0 ), '11A.40: Preflight detects 1 dependent child page that risks becoming orphaned' );
	test_assert_true( false !== stripos( implode( ' ', (array) ( $pf_hub['warnings'] ?? [] ) ), 'dependent' ) || false !== stripos( implode( ' ', (array) ( $pf_hub['warnings'] ?? [] ) ), 'downstream' ), '11A.41: Preflight includes downstream orphan warning for hub page' );

	// Tool_Diagnose_Page surfaces click_depth + deep_click_depth + exempts homepage from orphan_page_zero_inbound
	$diag_tool  = new Tool_Diagnose_Page( $adapter, $guard, $indexer, null );
	$diag_deep  = $diag_tool->handle( [ 'post_id' => 11006, 'compact' => true ] );
	$deep_codes = array_column( (array) ( $diag_deep['issues'] ?? [] ), 'code' );
	test_assert_same( 4, (int) ( $diag_deep['links']['click_depth'] ?? -1 ), '11A.42: diagnose_page reports click_depth=4 in links section' );
	test_assert_true( in_array( 'deep_click_depth', $deep_codes, true ), '11A.43: diagnose_page flags deep_click_depth issue on depth>=4 page' );

	$diag_home  = $diag_tool->handle( [ 'post_id' => 11001, 'compact' => true ] );
	$home_codes = array_column( (array) ( $diag_home['issues'] ?? [] ), 'code' );
	test_assert_true( ! in_array( 'orphan_page_zero_inbound', $home_codes, true ), '11A.44: diagnose_page does NOT falsely flag homepage (click_depth=0) as orphan' );

	// =========================================================================
	// 7. Blog Home Fallback Root Strategy (page_on_front = 0)
	// =========================================================================
	update_option( 'page_on_front', 0, false );
	$blog_graph = $indexer->rebuild_architecture_graph( [ 'persist' => false ] );
	test_assert_same( 'latest_posts_blog_home', $blog_graph['root_strategy'] ?? '', '11A.45: Falls back to latest_posts_blog_home when no static front page is set' );
}
