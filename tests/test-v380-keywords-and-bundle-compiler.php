<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Integrations\Client_Approval_Portal;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Optimization_Bundle_Compiler;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;
use WP_SEO_MCP\Tools\Tool_Optimization_Bundle;

function run_v380_keywords_and_bundle_compiler_tests(): void {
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
		'allowed_post_types' => [ 'post', 'page', 'attachment' ],
	] );

	$adapter   = new Native_Adapter();
	$auth      = new Auth();
	$guard     = new Guard( $auth, $adapter );
	$logger    = new Audit_Logger( $adapter, $auth );
	$indexer   = new Content_Indexer( $guard, $adapter );
	$gsc_store = new GSC_Store();
	$preflight = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc_store );
	$portal    = new Client_Approval_Portal( $logger );

	// Seed site posts for mapping & bundle compiler tests.
	$GLOBALS['wp_test_posts'][1001] = new WP_Post( [
		'ID'           => 1001,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'seo-guide',
		'post_title'   => 'راهنمای جامع بهینه سازی سایت',
		'post_excerpt' => 'خلاصه اولیه راهنما',
		'post_content' => 'محتوای تخصصی سئو و بهینه‌سازی سایت وردپرس',
	] );
	update_post_meta( 1001, '_elementor_edit_mode', 'builder' );
	update_post_meta( 1001, '_elementor_data', (string) wp_json_encode( [
		[
			'id'       => 'sec_1001',
			'elType'   => 'container',
			'settings' => new \stdClass(),
			'elements' => [
				[
					'id'         => 'w_acc_1',
					'elType'     => 'widget',
					'widgetType' => 'accordion',
					'settings'   => [
						'tabs' => [
							[ '_id' => 't1', 'tab_title' => 'سوال اول', 'tab_content' => '<p>پاسخ اول</p>' ],
						],
					],
				],
			],
		],
	], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	$indexer->index_post( $GLOBALS['wp_test_posts'][1001], true );

	$GLOBALS['wp_test_posts'][1002] = new WP_Post( [
		'ID'           => 1002,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'wordpress-speed',
		'post_title'   => 'افزایش سرعت وردپرس',
		'post_content' => 'آموزش افزایش سرعت وردپرس و بهینه‌سازی تصاویر',
	] );
	$indexer->index_post( $GLOBALS['wp_test_posts'][1002], true );

	$GLOBALS['wp_test_posts'][1003] = new WP_Post( [
		'ID'             => 1003,
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'image/jpeg',
		'post_name'      => 'hero-seo',
		'post_title'     => 'تصویر هدر',
	] );

	// =========================================================================
	// PART A: Keyword Intelligence Engine (research_keywords)
	// =========================================================================
	global $wpdb;
	$today = gmdate( 'Y-m-d', time() - 86400 );
	// 1. Untargeted query on post 1001 (optimize_existing)
	$wpdb->insert( $gsc_store->get_table_name(), [
		'metric_date'    => $today,
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'page_url'       => 'https://example.com/seo-guide/',
		'post_id'        => 1001,
		'query_text'     => 'خرید پکیج سئو وردپرس',
		'clicks'         => 15,
		'impressions'    => 1200,
		'ctr'            => 1.25,
		'position'       => 8.4,
	] );
	// 2. Cannibalized query split across 1001 & 1002 (resolve_cannibalization)
	$wpdb->insert( $gsc_store->get_table_name(), [
		'metric_date'    => $today,
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'page_url'       => 'https://example.com/seo-guide/',
		'post_id'        => 1001,
		'query_text'     => 'بهترین افزونه سرعت وردپرس',
		'clicks'         => 8,
		'impressions'    => 500,
		'ctr'            => 1.6,
		'position'       => 11.2,
	] );
	$wpdb->insert( $gsc_store->get_table_name(), [
		'metric_date'    => $today,
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'page_url'       => 'https://example.com/wordpress-speed/',
		'post_id'        => 1002,
		'query_text'     => 'بهترین افزونه سرعت وردپرس',
		'clicks'         => 10,
		'impressions'    => 450,
		'ctr'            => 2.2,
		'position'       => 9.8,
	] );
	// 3. Generic mismatch on position 24 (create_new_page)
	$wpdb->insert( $gsc_store->get_table_name(), [
		'metric_date'    => $today,
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'page_url'       => 'https://example.com/',
		'post_id'        => 9999,
		'query_text'     => 'آموزش کامل گوگل آنالیتیکس ۴',
		'clicks'         => 2,
		'impressions'    => 600,
		'ctr'            => 0.33,
		'position'       => 24.5,
	] );

	$kw_engine = new Keyword_Intelligence_Engine( $gsc_store, $indexer, $adapter, $preflight );
	$kw_tool   = new Tool_Keyword_Research( $guard, $kw_engine );

	$gaps = $kw_tool->handle( [ 'action' => 'mine_gsc_gaps', 'min_impressions' => 100 ] );
	test_assert_true( ! is_wp_error( $gaps ) && 3 === ( $gaps['total_clusters'] ?? 0 ), 'V380A.1: mine_gsc_gaps returns 3 clusters' );

	$by_pillar = [];
	foreach ( (array) ( $gaps['clusters'] ?? [] ) as $c ) {
		$by_pillar[ (string) $c['pillar_keyword'] ] = $c;
	}
	test_assert_same( 'optimize_existing', $by_pillar['خرید پکیج سئو وردپرس']['action'] ?? '', 'V380A.2: untargeted query classified as optimize_existing' );
	test_assert_same( 'transactional', $by_pillar['خرید پکیج سئو وردپرس']['intent'] ?? '', 'V380A.3: Persian buy query classified as transactional' );
	test_assert_true( ( $by_pillar['خرید پکیج سئو وردپرس']['opportunity_score'] ?? 0 ) >= 60, 'V380A.4: transactional gap has high opportunity_score' );
	test_assert_same( 'resolve_cannibalization', $by_pillar['بهترین افزونه سرعت وردپرس']['action'] ?? '', 'V380A.5: split query classified as resolve_cannibalization' );
	test_assert_same( 'commercial', $by_pillar['بهترین افزونه سرعت وردپرس']['intent'] ?? '', 'V380A.6: Persian comparison/best query classified as commercial' );
	test_assert_same( 'create_new_page', $by_pillar['آموزش کامل گوگل آنالیتیکس ۴']['action'] ?? '', 'V380A.7: weak non-dedicated query classified as create_new_page' );
	test_assert_same( 'informational', $by_pillar['آموزش کامل گوگل آنالیتیکس ۴']['intent'] ?? '', 'V380A.8: Persian how/guide query classified as informational' );

	// cluster_and_map with Persian ZWNJ & Arabic Kaf/Ye normalization
	$mapped = $kw_tool->handle( [
		'action'   => 'cluster_and_map',
		'keywords' => [
			[ 'keyword' => 'بهینه سازی سایت وردپرس', 'impressions' => 500 ],
			[ 'keyword' => 'بهینه‌سازی سايت وردپرس', 'impressions' => 200 ],
			[ 'keyword' => 'خرید هاست ابری', 'impressions' => 300 ],
		],
	] );
	test_assert_true( ! is_wp_error( $mapped ) && 2 === ( $mapped['total_clusters'] ?? 0 ), 'V380A.9: cluster_and_map merges ZWNJ/Arabic variants' );
	test_assert_true( ! empty( $mapped['clusters'][0]['content_brief_hints']['suggested_h1_angle'] ), 'V380A.10: cluster_and_map includes content_brief_hints' );

	// expand_seed offline filter + 24h transient cache hit
	$filter_calls = 0;
	add_filter(
		'wp_seo_mcp_keyword_suggest_response',
		static function ( $resp, string $url, string $query ) use ( &$filter_calls ) {
			$filter_calls++;
			return [ $query . ' رایگان', 'بهترین ' . $query ];
		},
		10,
		3
	);
	$exp1 = $kw_tool->handle( [ 'action' => 'expand_seed', 'seed' => 'سئو تکنیکال', 'modifiers' => [ 'questions' ] ] );
	test_assert_true( ! is_wp_error( $exp1 ) && false === ( $exp1['cache_hit'] ?? true ), 'V380A.11: expand_seed first call misses cache' );
	test_assert_true( $filter_calls >= 1 && ( $exp1['raw_count'] ?? 0 ) >= 2, 'V380A.12: expand_seed collects offline filtered suggestions' );

	$calls_before = $filter_calls;
	$exp2         = $kw_tool->handle( [ 'action' => 'expand_seed', 'seed' => 'سئو تکنیکال', 'modifiers' => [ 'questions' ] ] );
	test_assert_true( ! is_wp_error( $exp2 ) && true === ( $exp2['cache_hit'] ?? false ) && $calls_before === $filter_calls, 'V380A.13: expand_seed second call hits 24h transient cache' );

	// =========================================================================
	// PART B: Multi-Surface Optimization Bundle Compiler
	// =========================================================================
	$compiler    = new Optimization_Bundle_Compiler( $guard, $adapter, $logger, $preflight, $portal );
	$bundle_tool = new Tool_Optimization_Bundle( $guard, $compiler );

	// 1. lint_bundle: duplicate title in bundle + pixel width overflow + missing widget
	$bad_lint = $bundle_tool->handle( [
		'action'     => 'lint_bundle',
		'operations' => [
			[
				'op_type'       => 'seo_meta',
				'post_id'       => 1001,
				'title'         => 'تایتل تکراری در بسته برای تست عرض پیکسلی و سرریز متنی در نتایج جستجوی گوگل و بررسی عملکرد آن',
				'focus_keyword' => 'سئو سایت',
			],
			[
				'op_type'       => 'seo_meta',
				'post_id'       => 1002,
				'title'         => 'تایتل تکراری در بسته برای تست عرض پیکسلی و سرریز متنی در نتایج جستجوی گوگل و بررسی عملکرد آن',
				'focus_keyword' => 'سئو سایت',
			],
			[
				'op_type'   => 'elementor_widget',
				'post_id'   => 1001,
				'widget_id' => 'non_existent_widget',
				'text'      => 'Should fail',
			],
		],
	] );
	test_assert_true( ! is_wp_error( $bad_lint ) && false === ( $bad_lint['valid'] ?? true ), 'V380B.1: lint_bundle marks duplicate/missing bundle invalid' );
	test_assert_true( ( $bad_lint['blocked_count'] ?? 0 ) >= 2, 'V380B.2: lint_bundle reports blocking errors' );
	test_assert_true( ! empty( $bad_lint['lint_report']['warnings'] ), 'V380B.3: lint_bundle reports SERP pixel overflow warning' );

	// stage_bundle must reject invalid bundle
	$bad_stage = $bundle_tool->handle( [
		'action'     => 'stage_bundle',
		'operations' => [
			[ 'op_type' => 'elementor_widget', 'post_id' => 1001, 'widget_id' => 'missing_w', 'text' => 'X' ],
		],
	] );
	test_assert_true( is_wp_error( $bad_stage ) && 'mcp_bundle_lint_failed' === $bad_stage->get_error_code(), 'V380B.4: stage_bundle blocks on lint errors' );

	// 2. Valid heterogeneous stage_bundle + create_approval_link + apply_staged + verify + rollback
	$stage_ok = $bundle_tool->handle( [
		'action'               => 'stage_bundle',
		'bundle_label'         => 'sprint_q4',
		'create_approval_link' => true,
		'client_label'         => 'مشتری تست',
		'operations'           => [
			[
				'op_type'     => 'seo_meta',
				'post_id'     => 1001,
				'title'       => 'راهنمای سئو وردپرس ۱۴۰۵',
				'description' => 'آموزش کامل و کاربردی بهینه‌سازی سایت وردپرس برای افزایش ترافیک ارگانیک و فروش.',
			],
			[
				'op_type'      => 'post_core',
				'post_id'      => 1001,
				'post_title'   => 'راهنمای جامع سئو وردپرس ۱۴۰۵',
				'post_excerpt' => 'خلاصه به‌روزشده راهنما',
			],
			[
				'op_type'   => 'elementor_widget',
				'post_id'   => 1001,
				'widget_id' => 'w_acc_1',
				'field'     => 'tabs[0].tab_title',
				'text'      => 'سوال به‌روزشده سئو',
			],
			[
				'op_type'  => 'media_meta',
				'post_id'  => 1003,
				'alt_text' => 'آلت تصویر هدر سئو',
				'title'    => 'تصویر هدر سئو',
			],
			[
				'op_type'     => 'schema_patch',
				'post_id'     => 1001,
				'patch_key'   => 'bundle_art_patch',
				'target_type' => 'Article',
				'text_fields' => [ 'headline' => 'تیتر پچ‌شده از بسته' ],
			],
			// Unchanged post_core op should be skipped cleanly
			[
				'op_type'    => 'post_core',
				'post_id'    => 1002,
				'post_title' => 'افزایش سرعت وردپرس',
			],
		],
	] );
	test_assert_true( ! is_wp_error( $stage_ok ) && 'staged_for_approval' === ( $stage_ok['status'] ?? '' ), 'V380B.5: heterogeneous stage_bundle succeeds even in live_safe mode' );
	test_assert_same( 6, (int) ( $stage_ok['staged_count'] ?? 0 ), 'V380B.6: 6 staged mutations created (2 seo_meta + 1 post_core + 1 elementor + 1 media + 1 schema)' );
	test_assert_same( 1, (int) ( $stage_ok['skipped_count'] ?? 0 ), 'V380B.7: unchanged operation skipped cleanly' );
	test_assert_true( ! empty( $stage_ok['approval_portal']['jti'] ) && 'wp_admin_only' === ( $stage_ok['approval_portal']['delivery'] ?? '' ), 'V380B.8: Client_Approval_Portal link issued in wp_admin_only mode' );
	test_assert_true( ! isset( $stage_ok['approval_portal']['token'] ) && ! isset( $stage_ok['approval_portal']['portal_url'] ), 'V380B.8b: stage_bundle withholds raw approval token and portal_url from MCP response' );

	// Apply all staged logs and verify live mutations
	foreach ( (array) ( $stage_ok['log_ids'] ?? [] ) as $lid ) {
		$applied = $logger->apply_staged( (int) $lid );
		test_assert_true( true === $applied, "V380B.9: apply_staged succeeds for log {$lid}" );
	}

	test_assert_same( 'راهنمای سئو وردپرس ۱۴۰۵', $adapter->get_field( 1001, 'title' ), 'V380B.10: seo_meta title applied' );
	test_assert_same( 'راهنمای جامع سئو وردپرس ۱۴۰۵', $GLOBALS['wp_test_posts'][1001]->post_title, 'V380B.11: post_core title applied' );
	test_assert_same( 'سوال به‌روزشده سئو', Elementor_DOM_Helper::read_widget_state( 1001, 'w_acc_1', 'tabs[0].tab_title' )['text'] ?? '', 'V380B.12: elementor repeater applied' );
	test_assert_same( 'آلت تصویر هدر سئو', (string) get_post_meta( 1003, '_wp_attachment_image_alt', true ), 'V380B.13: media alt_text applied' );

	// Rollback first staged item (seo:title) and verify restoration
	$rb_first = $logger->rollback( (int) $stage_ok['log_ids'][0] );
	test_assert_true( true === $rb_first, 'V380B.14: rollback of bundle item succeeds' );
	test_assert_same( '', $adapter->get_field( 1001, 'title' ), 'V380B.15: seo_meta title restored on rollback' );

	// =========================================================================
	// PART C: Zero-Bloat Enhancements (Terms, Link/Redirect Bundle + Chain Heal,
	//         Batch Impact Report, Blast-Radius Guard & Translation Twins)
	// =========================================================================

	// C1. Taxonomy term SEO & description editing via edit_site_and_meta_text
	$GLOBALS['wp_test_users'][1]->caps['manage_categories'] = true;
	$GLOBALS['wp_test_terms'][501] = (object) [
		'term_id'     => 501,
		'taxonomy'    => 'product_cat',
		'name'        => 'لپ‌تاپ گیمینگ',
		'slug'        => 'gaming-laptop',
		'count'       => 12,
		'description' => 'توضیح اولیه دسته‌بندی',
	];
	$site_tool = new \WP_SEO_MCP\Tools\Tool_Site_Meta_Text( $guard, $logger, $adapter );
	$term_list = $site_tool->handle( [ 'action' => 'list_taxonomy_terms', 'taxonomy' => 'product_cat' ] );
	test_assert_true( ! is_wp_error( $term_list ) && 1 === count( $term_list['terms'] ?? [] ), 'V380C.1: list_taxonomy_terms returns product_cat term' );
	$term_hash = (string) ( $term_list['terms'][0]['content_hash'] ?? '' );

	$term_stale = $site_tool->handle( [
		'action'        => 'update_taxonomy_term_seo',
		'term_id'       => 501,
		'taxonomy'      => 'product_cat',
		'description'   => 'X',
		'expected_hash' => 'bad_hash',
	] );
	test_assert_true( is_wp_error( $term_stale ) && 'mcp_stale_term' === $term_stale->get_error_code(), 'V380C.2: update_taxonomy_term_seo rejects stale hash' );

	$term_native_seo = $site_tool->handle( [
		'action'    => 'update_taxonomy_term_seo',
		'term_id'   => 501,
		'taxonomy'  => 'product_cat',
		'seo_title' => 'خرید لپ‌تاپ گیمینگ',
	] );
	test_assert_true( is_wp_error( $term_native_seo ) && 'mcp_seo_plugin_required' === $term_native_seo->get_error_code(), 'V380C.2b: native mode requires SEO plugin for term seo_title' );

	$term_upd = $site_tool->handle( [
		'action'        => 'update_taxonomy_term_seo',
		'term_id'       => 501,
		'taxonomy'      => 'product_cat',
		'description'   => 'بهترین لپ‌تاپ‌های گیمینگ با گارانتی',
		'expected_hash' => $term_hash,
	] );
	test_assert_true( ! is_wp_error( $term_upd ) && 'applied' === ( $term_upd['status'] ?? '' ), 'V380C.3: update_taxonomy_term_seo applied' );
	test_assert_true( ! empty( $term_upd['verification']['verified'] ), 'V380C.4: update_taxonomy_term_seo verified' );
	test_assert_same( 'بهترین لپ‌تاپ‌های گیمینگ با گارانتی', $GLOBALS['wp_test_terms'][501]->description, 'V380C.5: term description persisted' );

	$term_rb = $logger->rollback( (int) $term_upd['log_id'] );
	test_assert_true( true === $term_rb, 'V380C.6: taxonomy term rollback succeeds' );
	test_assert_same( 'توضیح اولیه دسته‌بندی', $GLOBALS['wp_test_terms'][501]->description, 'V380C.7: original term description restored' );

	// C2. internal_link & redirect in compile_optimization_bundle + heal_redirect_chains
	$mock_redir = new class() extends \WP_SEO_MCP\Adapters\Null_Redirect_Adapter {
		public array $items = [
			[ 'source' => '/old-a/', 'target' => 'https://example.com/mid-b/', 'code' => 301 ],
			[ 'source' => '/mid-b/', 'target' => 'https://example.com/final-c/', 'code' => 301 ],
			[ 'source' => '/loop-x/', 'target' => 'https://example.com/loop-y/', 'code' => 301 ],
			[ 'source' => '/loop-y/', 'target' => 'https://example.com/loop-x/', 'code' => 301 ],
		];
		public function get_redirects( int $limit = 100 ): array { return $this->items; }
		public function redirect_exists( string $source_uri ): bool {
			foreach ( $this->items as $it ) {
				if ( $it['source'] === $source_uri ) { return true; }
			}
			return false;
		}
	};
	$redir_tool = new \WP_SEO_MCP\Tools\Tool_Redirects( $guard, $logger, $mock_redir, $adapter, $indexer, $gsc_store );
	$healed_dry = $redir_tool->handle( [ 'action' => 'heal_redirect_chains', 'dry_run' => true ] );
	test_assert_true( ! is_wp_error( $healed_dry ) && 1 === ( $healed_dry['chains_detected'] ?? 0 ), 'V380C.8: heal_redirect_chains detects A->B->C chain' );
	test_assert_same( 'https://example.com/final-c/', $healed_dry['chains'][0]['flattened_target'] ?? '', 'V380C.9: chain flattened to /final-c/' );
	test_assert_same( 2, (int) ( $healed_dry['loops_detected'] ?? 0 ), 'V380C.10: redirect loops detected' );

	$saved_mode_settings           = get_option( 'wp_seo_mcp_settings', [] );
	$ro_settings                   = $saved_mode_settings;
	$ro_settings['execution_mode'] = 'read_only';
	update_option( 'wp_seo_mcp_settings', $ro_settings );
	$healed_ro = $redir_tool->handle( [ 'action' => 'heal_redirect_chains', 'dry_run' => false ] );
	test_assert_true( is_wp_error( $healed_ro ) && 'mcp_read_only_mode' === $healed_ro->get_error_code(), 'V380C.10b: heal_redirect_chains blocks staging in read_only mode' );
	update_option( 'wp_seo_mcp_settings', $saved_mode_settings );

	$healed_stage = $redir_tool->handle( [ 'action' => 'heal_redirect_chains', 'dry_run' => false ] );
	test_assert_true( ! is_wp_error( $healed_stage ) && 1 === count( $healed_stage['staged_log_ids'] ?? [] ), 'V380C.11: heal_redirect_chains stages flattened redirect' );

	$link_engine    = new \WP_SEO_MCP\Integrations\Internal_Link_Engine( $indexer );
	$full_compiler  = new Optimization_Bundle_Compiler( $guard, $adapter, $logger, $preflight, $portal, $link_engine, $mock_redir );
	$full_btool     = new \WP_SEO_MCP\Tools\Tool_Optimization_Bundle( $guard, $full_compiler );
	$link_redir_bnd = $full_btool->handle( [
		'action'     => 'stage_bundle',
		'operations' => [
			[
				'op_type'     => 'internal_link',
				'post_id'     => 1002,
				'target_url'  => 'https://example.com/seo-guide/',
				'anchor_text' => 'بهینه‌سازی تصاویر',
			],
			[
				'op_type'    => 'redirect',
				'post_id'    => 0,
				'source_url' => '/legacy-promo/',
				'target_url' => 'https://example.com/seo-guide/',
				'header_code'=> 301,
			],
		],
	] );
	test_assert_true( ! is_wp_error( $link_redir_bnd ) && 2 === ( $link_redir_bnd['staged_count'] ?? 0 ), 'V380C.12: bundle compiles internal_link + redirect ops' );

	// C3. measure_batch_impact in generate_seo_report
	$rep_gen  = new \WP_SEO_MCP\Integrations\Report_Generator( $guard, $adapter, $logger, $mock_redir, $indexer, $link_engine, $gsc_store );
	$rep_tool = new \WP_SEO_MCP\Tools\Tool_Reports( $guard, $rep_gen, $portal );
	$imp_rep  = $rep_tool->handle( [
		'action'      => 'measure_batch_impact',
		'batch_id'    => (string) $stage_ok['batch_id'],
		'window_days' => 14,
	] );
	test_assert_true( ! is_wp_error( $imp_rep ) && 'measure_batch_impact' === ( $imp_rep['report_type'] ?? '' ), 'V380C.13: measure_batch_impact report generated' );
	test_assert_true( isset( $imp_rep['data']['recommended_action'], $imp_rep['data']['pages'][0]['baseline_adjusted'] ), 'V380C.14: measure_batch_impact includes baseline-adjusted verdict' );
	$imp_csv = $rep_tool->handle( [
		'action'      => 'measure_batch_impact',
		'batch_id'    => (string) $stage_ok['batch_id'],
		'window_days' => 14,
		'format'      => 'csv',
	] );
	test_assert_true( ! is_wp_error( $imp_csv ) && false !== strpos( (string) ( $imp_csv['csv'] ?? '' ), '"post_id","verdict"' ), 'V380C.14b: measure_batch_impact CSV renders dedicated page columns' );

	// C4. Global template blast-radius guard + multilingual translation_twins
	$cur_settings                       = get_option( 'wp_seo_mcp_settings', [] );
	$cur_settings['allowed_post_types'] = [ 'post', 'page', 'attachment', 'elementor_library' ];
	update_option( 'wp_seo_mcp_settings', $cur_settings );

	$GLOBALS['wp_test_posts'][1004] = new WP_Post( [
		'ID'          => 1004,
		'post_type'   => 'elementor_library',
		'post_status' => 'publish',
		'post_name'   => 'global-header',
		'post_title'  => 'Global Header Template',
	] );
	update_post_meta( 1004, '_elementor_edit_mode', 'builder' );
	update_post_meta( 1004, '_elementor_data', (string) wp_json_encode( [
		[
			'id'       => 'sec_tpl',
			'elType'   => 'container',
			'settings' => new \stdClass(),
			'elements' => [
				[ 'id' => 'w_hdr', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'Old Global Title' ] ],
			],
		],
	] ) );
	$el_tool  = new \WP_SEO_MCP\Tools\Tool_Elementor_Text( $guard, $logger );
	$tpl_lint = $full_btool->handle( [
		'action'     => 'lint_bundle',
		'operations' => [
			[ 'op_type' => 'elementor_widget', 'post_id' => 1004, 'widget_id' => 'w_hdr', 'text' => 'New Global Title' ],
		],
	] );
	test_assert_same( 'global_template_blast_radius', $tpl_lint['lint_report']['warnings'][0]['code'] ?? '', 'V380C.15: bundle emits global_template_blast_radius warning for elementor_library' );

	add_filter( 'wpml_element_trid', static fn( $v, $pid ) => 1001 === (int) $pid ? 77 : $v, 10, 2 );
	add_filter( 'wpml_get_element_translations', static fn( $v, $trid ) => 77 === $trid ? [ 'en' => (object) [ 'element_id' => 1002 ] ] : $v, 10, 2 );
	$surf_tool = new \WP_SEO_MCP\Tools\Tool_Editable_Surfaces( $guard, $adapter );
	$surf_res  = $surf_tool->handle( [ 'post_id' => 1001, 'include' => [ 'core' ] ] );
	test_assert_true( ! is_wp_error( $surf_res ) && 1002 === ( $surf_res['translation_twins'][0]['post_id'] ?? 0 ), 'V380C.16: inspect_editable_surfaces surfaces WPML translation_twins' );

	// =========================================================================
	// PART D: Security Hardening (Anti Self-Approval, Read-Only, Kill-Switch & License)
	// =========================================================================
	// D1. stage_bundle with create_approval_link=true requires technical_admin scope
	$low_auth = new Auth();
	$low_auth->set_client_context( 'tok_low_scope', [ 'read_only', 'meta_write', 'content_write' ] );
	$low_guard    = new Guard( $low_auth );
	$low_compiler = new Optimization_Bundle_Compiler( $low_guard, $adapter, $logger, $preflight, $portal );
	$low_res      = $low_compiler->stage_bundle(
		[ [ 'op_type' => 'seo_meta', 'post_id' => 1001, 'title' => 'Low Scope Attempt' ] ],
		[ 'create_approval_link' => true ]
	);
	test_assert_true( is_wp_error( $low_res ) && 'mcp_insufficient_scope' === $low_res->get_error_code(), 'V380D.1: stage_bundle(create_approval_link=true) requires technical_admin scope' );

	// D2. stage_bundle and apply_staged are blocked in read_only mode
	$ro_settings                   = get_option( 'wp_seo_mcp_settings', [] );
	$ro_settings['execution_mode'] = 'read_only';
	update_option( 'wp_seo_mcp_settings', $ro_settings );

	$ro_stage = $bundle_tool->handle( [
		'action'     => 'stage_bundle',
		'operations' => [ [ 'op_type' => 'seo_meta', 'post_id' => 1001, 'title' => 'Blocked In Read Only' ] ],
	] );
	test_assert_true( is_wp_error( $ro_stage ) && 'mcp_read_only_mode' === $ro_stage->get_error_code(), 'V380D.2: stage_bundle blocked in read_only mode' );

	$pending_ro_id = $logger->record( 'update_seo_metadata', 1001, 'seo:title', '', 'Should Stay Pending', Audit_Logger::STATUS_PENDING, [ 'batch_id' => 'batch_ro_guard' ] );
	$ro_apply      = $logger->apply_staged( $pending_ro_id );
	test_assert_true( is_wp_error( $ro_apply ) && 'mcp_read_only_mode' === $ro_apply->get_error_code(), 'V380D.3: apply_staged blocked in read_only mode' );

	// Issue a valid portal token while in staging, then test portal guards under read_only, enabled=false, and inactive license
	$ro_settings['execution_mode'] = 'staging';
	update_option( 'wp_seo_mcp_settings', $ro_settings );
	$sec_link  = $portal->create_approval_link( 'batch_ro_guard', 24, 'Security Test' );
	$sec_token = is_array( $sec_link ) ? (string) ( $sec_link['token'] ?? '' ) : '';
	test_assert_true( '' !== $sec_token, 'V380D.4: Direct portal token issued while enabled and in staging' );

	// D3. Portal POST approve blocked in read_only mode without consuming token
	$ro_settings['execution_mode'] = 'read_only';
	update_option( 'wp_seo_mcp_settings', $ro_settings );
	$portal_ro_post = $portal->handle_post( new \WP_REST_Request( [], (string) wp_json_encode( [ 'token' => $sec_token, 'decision' => 'approve' ] ), 'POST', '/seo-mcp/v1/approval-portal' ) );
	test_assert_same( 403, $portal_ro_post->get_status(), 'V380D.5: Approval portal POST approve blocked with 403 in read_only mode' );
	test_assert_same( 'mcp_read_only_mode', $portal_ro_post->get_data()['error'] ?? '', 'V380D.5b: Approval portal returns mcp_read_only_mode' );

	// D4. Portal GET and POST blocked with 503 when enabled=false (kill switch)
	$ro_settings['execution_mode'] = 'staging';
	$ro_settings['enabled']        = false;
	update_option( 'wp_seo_mcp_settings', $ro_settings );
	$portal_off_get  = $portal->handle_get( new \WP_REST_Request( [], '', 'GET', '/seo-mcp/v1/approval-portal', [ 'token' => $sec_token, 'format' => 'json' ] ) );
	$portal_off_post = $portal->handle_post( new \WP_REST_Request( [], (string) wp_json_encode( [ 'token' => $sec_token, 'decision' => 'approve' ] ), 'POST', '/seo-mcp/v1/approval-portal' ) );
	test_assert_same( 503, $portal_off_get->get_status(), 'V380D.6: Approval portal GET blocked with 503 when enabled=false' );
	test_assert_same( 503, $portal_off_post->get_status(), 'V380D.7: Approval portal POST blocked with 503 when enabled=false' );

	// D5. Portal enforces active license when enforcement is enabled on non-local host
	$ro_settings['enabled'] = true;
	update_option( 'wp_seo_mcp_settings', $ro_settings );
	$prev_home                  = $GLOBALS['wp_test_home_url'] ?? 'https://example.com';
	$GLOBALS['wp_test_home_url'] = 'https://prod-unlicensed.example.org';
	$lic_filter                 = static fn(): bool => true;
	add_filter( 'wp_seo_mcp_license_enforce', $lic_filter );
	$portal_unlic = $portal->handle_post( new \WP_REST_Request( [], (string) wp_json_encode( [ 'token' => $sec_token, 'decision' => 'approve' ] ), 'POST', '/seo-mcp/v1/approval-portal' ) );
	test_assert_same( 403, $portal_unlic->get_status(), 'V380D.8: Approval portal blocked with 403 when license enforcement is active and unlicensed' );
	test_assert_same( 'mcp_license_inactive', $portal_unlic->get_data()['error'] ?? '', 'V380D.8b: Approval portal returns mcp_license_inactive' );
	$GLOBALS['wp_test_home_url'] = $prev_home;
	unset( $GLOBALS['wp_test_filters']['wp_seo_mcp_license_enforce'] );
}
