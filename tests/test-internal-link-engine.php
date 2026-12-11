<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Internal_Links_Manager;

function run_internal_link_engine_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'               => true,
			'bound_user_id'         => 1,
			'execution_mode'        => 'live_safe',
			'allowed_post_types'    => [ 'post', 'page' ],
			'protect_page_builders' => true,
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_ile', [ 'read_only', 'content_write' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );
	$indexer = new Content_Indexer( $guard, $adapter );
	$engine  = new Internal_Link_Engine( $indexer );
	$tool    = new Tool_Internal_Links_Manager( $guard, $engine, $logger, $indexer );

	// =========================================================================
	// 1. Lossless HTML scanner (ZWNJ, ي/ك, forbidden tags, word boundary)
	// =========================================================================
	$html_sample = '<!-- کلاس‌های زبان انگلیسی --><h2>کلاس‌های زبان انگلیسی</h2><a href="/x">کلاس‌های زبان انگلیسی</a><button>کلاس‌های زبان انگلیسی</button><code>کلاس‌های زبان انگلیسی</code><p>اینجا زبان‌آموزی مهم است و کلاس‌های زبان انگليسي بسیار کاربردی است.</p>';
	$ins         = Internal_Link_Engine::insert_link_into_html( $html_sample, 'کلاس‌های زبان انگلیسی', 'https://example.com/دوره/' );
	test_assert_true( is_array( $ins ), 'insert_link_into_html succeeds on safe paragraph occurrence' );
	test_assert_true( false !== strpos( $ins['html'] ?? '', '<a href="https://example.com/دوره/">کلاس‌های زبان انگليسي</a>' ), 'insert_link_into_html matches ي/ك variant, preserves UTF-8 URL, and skips forbidden tags' );
	test_assert_true( false !== strpos( $ins['html'] ?? '', '<h2>کلاس‌های زبان انگلیسی</h2>' ), 'Heading remains untouched' );
	test_assert_true( false !== strpos( $ins['html'] ?? '', '<!-- کلاس‌های زبان انگلیسی -->' ), 'HTML comment remains untouched' );

	$boundary = Internal_Link_Engine::insert_link_into_html( '<p>زبان‌آموزی مدرن</p>', 'زبان', '/lang/' );
	test_assert_same( null, $boundary, 'Word boundary prevents partial match inside زبان‌آموزی' );

	// =========================================================================
	// 2. Semantic BM25 + Taxonomy + Orphan Priority + Exclusions
	// =========================================================================
	$GLOBALS['wp_test_posts'][601] = new WP_Post(
		[
			'ID'           => 601,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'ielts-course',
			'post_title'   => 'دوره آموزش آیلتس',
			'post_content' => '<p>دوره آموزش آیلتس برای تقویت مکالمه و رایتینگ زبان انگلیسی.</p>',
		]
	);
	$adapter->update_field( 601, 'focus_keyword', 'آموزش آیلتس' );

	$GLOBALS['wp_test_posts'][602] = new WP_Post(
		[
			'ID'           => 602,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'ielts-guide',
			'post_title'   => 'راهنمای کامل زبان انگلیسی',
			'post_content' => '<p>برای موفقیت در آزمون، شرکت در آموزش آیلتس و تمرین روزانه زبان انگلیسی توصیه می‌شود.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][603] = new WP_Post(
		[
			'ID'           => 603,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'cooking-rice',
			'post_title'   => 'طرز تهیه برنج ایرانی',
			'post_content' => '<p>نکات پخت برنج مجلسی با زعفران.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][604] = new WP_Post(
		[
			'ID'           => 604,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'hidden-ielts',
			'post_title'   => 'صفحه مخفی آموزش آیلتس',
			'post_content' => '<p>آموزش آیلتس ویژه.</p>',
		]
	);
	$adapter->update_robots( 604, [ 'noindex' ] );

	$GLOBALS['wp_test_posts'][605] = new WP_Post(
		[
			'ID'           => 605,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'already-linked',
			'post_title'   => 'مقاله لینک‌دار',
			'post_content' => '<p>قبلاً به <a href="/ielts-course/">آموزش آیلتس</a> لینک داده‌ایم.</p>',
		]
	);

	$GLOBALS['wp_test_object_terms'][601]['category'] = [ 10 ];
	$GLOBALS['wp_test_object_terms'][602]['category'] = [ 10 ];

	foreach ( [ 601, 602, 603, 604, 605 ] as $pid ) {
		$indexer->index_post( $GLOBALS['wp_test_posts'][ $pid ], true );
	}

	$sug = $tool->handle( [ 'action' => 'suggest', 'post_id' => 601, 'direction' => 'inbound', 'min_score' => 0.15 ] );
	$src_ids = array_column( $sug['suggestions'] ?? [], 'source_post_id' );
	test_assert_true( in_array( 602, $src_ids, true ), 'suggest finds related post 602 with shared category and BM25 match' );
	test_assert_true( ! in_array( 603, $src_ids, true ), 'suggest excludes unrelated post 603' );
	test_assert_true( ! in_array( 605, $src_ids, true ), 'suggest excludes already-linked post 605' );
	test_assert_same( 'آموزش آیلتس', $sug['suggestions'][0]['anchor_suggestion']['anchor_text'] ?? '', 'suggest discovers exact Persian anchor_suggestion' );

	$noindex_sug = $tool->handle( [ 'action' => 'suggest', 'post_id' => 604, 'direction' => 'inbound' ] );
	test_assert_error_code( 'mcp_target_is_noindex', $noindex_sug, 'suggest rejects noindex target post 604' );

	// =========================================================================
	// 3. audit_anchors (generic & repetitive >= 75%)
	// =========================================================================
	for ( $i = 701; $i <= 704; $i++ ) {
		$GLOBALS['wp_test_posts'][ $i ] = new WP_Post(
			[
				'ID'           => $i,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_name'    => 'anchor-src-' . $i,
				'post_title'   => 'Anchor Source ' . $i,
				'post_content' => '<p><a href="/ielts-course/">دوره آیلتس</a> and <a href="/cooking-rice/">اینجا کلیک کنید</a></p>',
			]
		);
		$indexer->index_post( $GLOBALS['wp_test_posts'][ $i ], true );
	}
	$anc_audit = $tool->handle( [ 'action' => 'audit_anchors' ] );
	test_assert_true( (int) ( $anc_audit['generic_anchors_count'] ?? 0 ) >= 4, 'audit_anchors detects generic Persian anchor اینجا کلیک کنید' );
	test_assert_true( (int) ( $anc_audit['repetitive_count'] ?? 0 ) >= 1, 'audit_anchors detects repetitive anchor >= 75%' );

	// =========================================================================
	// 4. Guards & Safe Insert across Elementor, Gutenberg, Classic
	// =========================================================================
	$ext_err = $tool->handle( [ 'action' => 'preview_insert', 'source_post_id' => 602, 'target_url' => 'https://evil.com/spam', 'anchor_text' => 'آموزش آیلتس' ] );
	test_assert_error_code( 'mcp_external_link_not_allowed', $ext_err, 'preview_insert rejects external URL' );

	$self_err = $tool->handle( [ 'action' => 'preview_insert', 'source_post_id' => 602, 'target_url' => '/ielts-guide/', 'anchor_text' => 'آموزش آیلتس' ] );
	test_assert_error_code( 'mcp_self_link_forbidden', $self_err, 'preview_insert rejects self-link' );

	// Elementor page with empty {} stdClass + __dynamic__ widget + button already linking to /cooking-rice/ + safe text-editor.
	$GLOBALS['wp_test_posts'][610] = new WP_Post(
		[
			'ID'           => 610,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'el-link-page',
			'post_title'   => 'Elementor Link Page',
			'post_content' => '',
		]
	);
	update_post_meta( 610, '_elementor_edit_mode', 'builder' );
	update_post_meta(
		610,
		'_elementor_data',
		wp_slash(
			(string) wp_json_encode(
				[
					[
						'id'       => 'sec1',
						'elType'   => 'section',
						'settings' => [ '_keep_empty' => new stdClass() ],
						'elements' => [
							[
								'id'         => 'w_dyn',
								'elType'     => 'widget',
								'widgetType' => 'text-editor',
								'settings'   => [
									'editor'      => '<p>آموزش آیلتس داینامیک</p>',
									'__dynamic__' => [ 'editor' => '[acf]' ],
								],
							],
							[
								'id'         => 'w_btn',
								'elType'     => 'widget',
								'widgetType' => 'button',
								'settings'   => [
									'text' => 'Cooking',
									'link' => [ 'url' => '/cooking-rice/' ],
								],
							],
							[
								'id'         => 'w_safe',
								'elType'     => 'widget',
								'widgetType' => 'text-editor',
								'settings'   => [
									'editor' => '<p>بهترین دوره آموزش آیلتس در ایران.</p>',
								],
							],
						],
					],
				],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		)
	);

	// Whole-page duplicate check catches link in w_btn even when inserting into w_safe.
	$dup_err = $tool->handle( [ 'action' => 'preview_insert', 'source_post_id' => 610, 'target_url' => '/cooking-rice/', 'anchor_text' => 'ایران' ] );
	test_assert_error_code( 'mcp_duplicate_link_exists', $dup_err, 'Whole-page check rejects duplicate link already present in another Elementor widget' );

	// classic_content blocked on Elementor page.
	$builder_err = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 610, 'target_url' => '/ielts-course/', 'anchor_text' => 'آموزش آیلتس', 'location_type' => 'classic_content' ] );
	test_assert_error_code( 'mcp_page_builder_locked', $builder_err, 'classic_content blocked on Elementor page' );

	// Apply insert on Elementor safe widget (skips w_dyn) + preserves empty {}.
	$el_apply = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 610, 'target_url' => '/ielts-course/', 'anchor_text' => 'آموزش آیلتس' ] );
	test_assert_same( 'applied', $el_apply['status'] ?? '', 'Elementor apply_insert applied' );
	test_assert_same( 'w_safe', $el_apply['location_id'] ?? '', 'Elementor apply_insert skipped __dynamic__ widget and chose w_safe' );
	$raw_after_el = (string) get_post_meta( 610, '_elementor_data', true );
	test_assert_true( false !== strpos( $raw_after_el, '"_keep_empty":{}' ), 'Elementor empty {} stdClass preserved after link insertion' );

	// Gutenberg paragraph apply_insert + rollback.
	$GLOBALS['wp_test_posts'][611] = new WP_Post(
		[
			'ID'           => 611,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'gb-link-post',
			'post_title'   => 'Gutenberg Link Post',
			'post_content' => "<!-- wp:heading --><h2>Title</h2><!-- /wp:heading -->\n\n<!-- wp:paragraph --><p>شرکت در آموزش آیلتس مفید است.</p><!-- /wp:paragraph -->",
		]
	);
	$gb_apply = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 611, 'target_url' => '/ielts-course/', 'anchor_text' => 'آموزش آیلتس' ] );
	test_assert_same( 'applied', $gb_apply['status'] ?? '', 'Gutenberg apply_insert applied' );
	test_assert_true( false !== strpos( $GLOBALS['wp_test_posts'][611]->post_content, '<h2>Title</h2>' ), 'Gutenberg neighboring heading preserved' );

	$gb_rb = $logger->rollback( (int) $gb_apply['log_id'], false );
	test_assert_true( true === $gb_rb, 'Gutenberg link:insert rollback succeeds' );
	test_assert_true( false === strpos( $GLOBALS['wp_test_posts'][611]->post_content, '<a href=' ), 'Gutenberg link:insert rollback removed inserted link' );

	// Classic post apply_insert + staging + stale snapshot + rollback conflict/force + 3-link cap.
	$GLOBALS['wp_test_posts'][612] = new WP_Post(
		[
			'ID'           => 612,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'classic-cap',
			'post_title'   => 'Classic Cap Post',
			'post_content' => '<p>اولین لینک پکیج یک، دومین لینک پکیج دو، سومین لینک پکیج سه، چهارمین لینک پکیج چهار.</p>',
		]
	);
	$c1 = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 612, 'target_url' => '/p1/', 'anchor_text' => 'پکیج یک' ] );
	$c2 = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 612, 'target_url' => '/p2/', 'anchor_text' => 'پکیج دو' ] );
	$c3 = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 612, 'target_url' => '/p3/', 'anchor_text' => 'پکیج سه' ] );
	test_assert_same( 'applied', $c1['status'] ?? '', 'Classic link 1 applied' );
	test_assert_same( 'applied', $c2['status'] ?? '', 'Classic link 2 applied' );
	test_assert_same( 'applied', $c3['status'] ?? '', 'Classic link 3 applied' );
	$c4 = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 612, 'target_url' => '/p4/', 'anchor_text' => 'پکیج چهار' ] );
	test_assert_error_code( 'mcp_link_cap_reached', $c4, '4th link insert in 24h blocked by mcp_link_cap_reached' );

	// Staging + stale snapshot + apply_staged + rollback conflict/force.
	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'staging',
			'allowed_post_types' => [ 'post', 'page' ],
		]
	);
	$staged = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 602, 'target_url' => '/ielts-course/', 'anchor_text' => 'آموزش آیلتس' ] );
	test_assert_same( 'pending_approval', $staged['status'] ?? '', 'Staging mode queues link:insert as pending_approval' );

	$GLOBALS['wp_test_posts'][602]->post_content .= '<p>Modified externally</p>';
	$stale = $logger->apply_staged( (int) $staged['log_id'] );
	test_assert_error_code( 'mcp_stale_snapshot', $stale, 'apply_staged detects modified classic content via mcp_stale_snapshot' );

	$staged2 = $tool->handle( [ 'action' => 'apply_insert', 'source_post_id' => 602, 'target_url' => '/ielts-course/', 'anchor_text' => 'آموزش آیلتس' ] );
	$app2    = $logger->apply_staged( (int) $staged2['log_id'] );
	test_assert_true( true === $app2, 'apply_staged succeeds on fresh link:insert' );

	$GLOBALS['wp_test_posts'][602]->post_content .= '<p>Another external edit</p>';
	$rb_conf = $logger->rollback( (int) $staged2['log_id'], false );
	test_assert_error_code( 'mcp_rollback_conflict', $rb_conf, 'rollback detects external edit via mcp_rollback_conflict' );

	$rb_force = $logger->rollback( (int) $staged2['log_id'], true );
	test_assert_true( true === $rb_force, 'rollback with force=true restores pre-staged content' );
}
