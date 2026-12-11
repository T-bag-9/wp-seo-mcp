<?php

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Gutenberg_Service;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Gutenberg_Blocks;

function run_gutenberg_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [ 'ID' => 1, 'user_login' => 'admin', 'roles' => [ 'administrator' ], 'caps' => [ 'manage_options' => true, 'edit_posts' => true, 'edit_post' => true, 'edit_others_posts' => true ] ];
	$GLOBALS['wp_test_users'][2] = (object) [ 'ID' => 2, 'user_login' => 'other_editor', 'roles' => [ 'editor' ], 'caps' => [ 'edit_posts' => true, 'edit_post' => true ] ];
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

	$auth = new Auth();
	$auth->set_client_context( 'tok_gb', [ 'read_only', 'meta_write', 'content_write' ] );
	$guard  = new Guard( $auth );
	$logger = new Audit_Logger( new Native_Adapter(), $auth );
	$tool   = new Tool_Gutenberg_Blocks( $guard, $logger );

	// Media attachment for sync_image_alts.
	$GLOBALS['wp_test_posts'][501] = new WP_Post(
		[
			'ID'           => 501,
			'post_type'    => 'attachment',
			'post_status'  => 'inherit',
			'post_title'   => 'Product Hero',
			'post_content' => '',
		]
	);
	update_post_meta( 501, '_wp_attachment_image_alt', 'New Media Library Alt' );

	// 1. Nested Gutenberg post + synced core/block.
	$nested_content = <<<'HTML'
<!-- wp:group {"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:heading {"level":2,"className":"custom-hero"} -->
<h2 class="wp-block-heading custom-hero">Old Heading</h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"className":"lead"} -->
<p class="lead">Old paragraph text.</p>
<!-- /wp:paragraph -->

<!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/old" rel="sponsored">Buy Now</a></div>
<!-- /wp:button -->

<!-- wp:image {"id":501} -->
<figure class="wp-block-image"><img src="https://example.com/hero.jpg" alt="Old Image Alt" class="wp-image-501"/><figcaption class="wp-element-caption">Keep this caption</figcaption></figure>
<!-- /wp:image -->

<!-- wp:image {"id":999} -->
<figure class="wp-block-image"><img src="https://example.com/missing.jpg" alt="" class="wp-image-999"/></figure>
<!-- /wp:image --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></div>
<!-- /wp:group -->

<!-- wp:block {"ref":42} /-->
HTML;

	$GLOBALS['wp_test_posts'][100] = new WP_Post(
		[
			'ID'           => 100,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Gutenberg Test Post',
			'post_content' => $nested_content,
		]
	);

	$list = $tool->execute( [ 'action' => 'list_blocks', 'post_id' => 100 ] );
	test_assert_true( is_array( $list ) && ! is_wp_error( $list ), 'list_blocks succeeds on nested Gutenberg post' );
	$paths = [];
	foreach ( $list['blocks'] ?? [] as $b ) {
		$paths[ $b['block_path'] ] = $b;
	}
	test_assert_same( 'core/heading', $paths['0.0.0.0']['block_name'] ?? '', 'Nested heading path 0.0.0.0 detected' );
	test_assert_true( ! empty( $paths['0.0.0.0']['editable'] ), 'Nested heading is editable' );
	test_assert_same( 'core/block', $paths['1']['block_name'] ?? '', 'Reusable core/block at path 1 detected' );
	test_assert_true( empty( $paths['1']['editable'] ), 'Reusable core/block is locked (editable=false)' );

	// 2. Locked core/block cannot be edited.
	$locked_res = $tool->execute( [ 'action' => 'update_block', 'post_id' => 100, 'block_path' => '1', 'text' => 'Hack' ] );
	test_assert_error_code( 'mcp_block_locked', $locked_res, 'update_block rejects core/block with mcp_block_locked' );

	// 3. Elementor post blocked by protect_page_builders.
	$GLOBALS['wp_test_posts'][101] = new WP_Post(
		[
			'ID'           => 101,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Elementor Page',
			'post_content' => '<!-- wp:paragraph --><p>Fallback</p><!-- /wp:paragraph -->',
		]
	);
	update_post_meta( 101, '_elementor_edit_mode', 'builder' );
	$el_res = $tool->execute( [ 'action' => 'list_blocks', 'post_id' => 101 ] );
	test_assert_error_code( 'mcp_page_builder_locked', $el_res, 'Elementor post returns mcp_page_builder_locked' );

	// 4. Post lock (_edit_lock by user 2).
	$GLOBALS['wp_test_posts'][102] = new WP_Post(
		[
			'ID'           => 102,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Locked Post',
			'post_content' => '<!-- wp:paragraph --><p>Locked</p><!-- /wp:paragraph -->',
		]
	);
	update_post_meta( 102, '_edit_lock', time() . ':2' );
	$lock_err = $tool->execute( [ 'action' => 'update_block', 'post_id' => 102, 'block_path' => '0', 'text' => 'New' ] );
	test_assert_error_code( 'mcp_post_locked', $lock_err, 'Post locked by another user returns mcp_post_locked' );

	// 5. Classic post without blocks -> mcp_no_gutenberg_blocks.
	$GLOBALS['wp_test_posts'][103] = new WP_Post(
		[
			'ID'           => 103,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Classic Post',
			'post_content' => '<p>Just classic HTML without block comments.</p>',
		]
	);
	$classic_list = $tool->execute( [ 'action' => 'list_blocks', 'post_id' => 103 ] );
	test_assert_same( false, $classic_list['is_gutenberg'] ?? true, 'Classic post list_blocks reports is_gutenberg=false' );
	$classic_err = $tool->execute( [ 'action' => 'update_block', 'post_id' => 103, 'block_path' => '0', 'text' => 'New' ] );
	test_assert_error_code( 'mcp_no_gutenberg_blocks', $classic_err, 'Classic post update_block returns mcp_no_gutenberg_blocks' );

	// 6. core/heading update (level 2 -> 3 + Persian text + class preservation).
	$h_res = $tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 100,
			'block_path' => '0.0.0.0',
			'text'       => 'عنوان جدید سئو',
			'level'      => 3,
		]
	);
	test_assert_same( 'applied', $h_res['status'] ?? '', 'core/heading update applied in live_safe mode' );
	$post_html = (string) $GLOBALS['wp_test_posts'][100]->post_content;
	test_assert_true( false !== strpos( $post_html, '<h3 class="wp-block-heading custom-hero">عنوان جدید سئو</h3>' ), 'core/heading preserves classes, updates tag to h3, and writes Persian text' );

	// 7. core/paragraph update preserves class.
	$p_res = $tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 100,
			'block_path' => '0.0.0.1',
			'text'       => 'Updated paragraph copy.',
		]
	);
	test_assert_same( 'applied', $p_res['status'] ?? '', 'core/paragraph update applied' );
	$post_html = (string) $GLOBALS['wp_test_posts'][100]->post_content;
	test_assert_true( false !== strpos( $post_html, '<p class="lead">Updated paragraph copy.</p>' ), 'core/paragraph preserves lead class' );

	// 8. core/button javascript: URL blocked + valid & URL + rel preservation.
	$js_err = $tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 100,
			'block_path' => '0.0.0.2',
			'url'        => 'javascript:alert(1)',
		]
	);
	test_assert_error_code( 'mcp_unsafe_url', $js_err, 'core/button rejects javascript: URL with mcp_unsafe_url' );

	$btn_res = $tool->execute(
		[
			'action'      => 'update_block',
			'post_id'     => 100,
			'block_path'  => '0.0.0.2',
			'text'        => 'Shop Now',
			'url'         => 'https://example.com/shop?a=1&b=2',
			'is_external' => true,
			'nofollow'    => true,
		]
	);
	test_assert_same( 'applied', $btn_res['status'] ?? '', 'core/button update applied' );
	$btn_state = Gutenberg_Service::read_block_state( 100, '0.0.0.2' );
	test_assert_same( 'https://example.com/shop?a=1&b=2', $btn_state['url'] ?? '', 'core/button round-trips & URL cleanly' );
	$post_html = (string) $GLOBALS['wp_test_posts'][100]->post_content;
	test_assert_true( false !== strpos( $post_html, 'sponsored' ) && false !== strpos( $post_html, 'nofollow' ) && false !== strpos( $post_html, 'noopener' ), 'core/button preserves sponsored rel alongside nofollow and noopener' );

	// 9. core/image update preserves <figcaption>.
	$img_res = $tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 100,
			'block_path' => '0.0.0.3',
			'alt'        => 'Updated Alt Text',
		]
	);
	test_assert_same( 'applied', $img_res['status'] ?? '', 'core/image update applied' );
	$post_html = (string) $GLOBALS['wp_test_posts'][100]->post_content;
	test_assert_true( false !== strpos( $post_html, 'alt="Updated Alt Text"' ), 'core/image alt updated' );
	test_assert_true( false !== strpos( $post_html, '<figcaption class="wp-element-caption">Keep this caption</figcaption>' ), 'core/image preserves <figcaption>' );

	// 10. sync_image_alts dry_run + apply + rollback + conflict/force.
	$dry = $tool->execute( [ 'action' => 'sync_image_alts', 'post_id' => 100, 'dry_run' => true ] );
	test_assert_same( 'dry_run', $dry['status'] ?? '', 'sync_image_alts dry_run returns dry_run status' );
	test_assert_same( 1, $dry['pending_sync_count'] ?? -1, 'sync_image_alts finds 1 pending image' );
	test_assert_same( 1, $dry['missing_in_media_count'] ?? -1, 'sync_image_alts reports 1 missing media attachment' );

	$sync_apply = $tool->execute( [ 'action' => 'sync_image_alts', 'post_id' => 100, 'dry_run' => false ] );
	test_assert_same( 'applied', $sync_apply['status'] ?? '', 'sync_image_alts applies update' );
	$img_state = Gutenberg_Service::read_block_state( 100, '0.0.0.3' );
	test_assert_same( 'New Media Library Alt', $img_state['alt'] ?? '', 'sync_image_alts wrote Media Library alt' );

	$rb_sync = $logger->rollback( (int) $sync_apply['log_id'], false );
	test_assert_true( true === $rb_sync, 'Rollback of gutenberg:alt_sync succeeds' );
	$img_state_after = Gutenberg_Service::read_block_state( 100, '0.0.0.3' );
	test_assert_same( 'Updated Alt Text', $img_state_after['alt'] ?? '', 'Rollback of gutenberg:alt_sync restores previous alt' );

	// 11. Staging mode + stale snapshot + apply_staged + rollback + mcp_rollback_conflict + force=true.
	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'               => true,
			'bound_user_id'         => 1,
			'execution_mode'        => 'staging',
			'allowed_post_types'    => [ 'post', 'page' ],
			'protect_page_builders' => true,
		]
	);

	$staged = $tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 100,
			'block_path' => '0.0.0.1',
			'text'       => 'Staged Paragraph V1',
		]
	);
	test_assert_same( 'pending_approval', $staged['status'] ?? '', 'Staging mode queues gutenberg:block as pending_approval' );

	// Mutate live block externally -> stale snapshot.
	Gutenberg_Service::apply_block_update( 100, [ 'block_path' => '0.0.0.1', 'block_name' => 'core/paragraph', 'text' => 'External Edit' ] );
	$stale = $logger->apply_staged( (int) $staged['log_id'] );
	test_assert_error_code( 'mcp_stale_snapshot', $stale, 'apply_staged detects modified block via mcp_stale_snapshot' );

	// Fresh stage + apply_staged.
	$staged2 = $tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 100,
			'block_path' => '0.0.0.1',
			'text'       => 'Staged Paragraph V2',
		]
	);
	$applied2 = $logger->apply_staged( (int) $staged2['log_id'] );
	test_assert_true( true === $applied2, 'apply_staged succeeds on fresh gutenberg:block' );
	$p_state2 = Gutenberg_Service::read_block_state( 100, '0.0.0.1' );
	test_assert_same( 'Staged Paragraph V2', $p_state2['text'] ?? '', 'apply_staged wrote Staged Paragraph V2' );

	// Mutate live block externally -> rollback conflict, then force=true.
	Gutenberg_Service::apply_block_update( 100, [ 'block_path' => '0.0.0.1', 'block_name' => 'core/paragraph', 'text' => 'Another Edit' ] );
	$rb_conflict = $logger->rollback( (int) $staged2['log_id'], false );
	test_assert_error_code( 'mcp_rollback_conflict', $rb_conflict, 'rollback detects external edit via mcp_rollback_conflict' );

	$rb_forced = $logger->rollback( (int) $staged2['log_id'], true );
	test_assert_true( true === $rb_forced, 'rollback with force=true restores pre-staged text' );
	$p_state3 = Gutenberg_Service::read_block_state( 100, '0.0.0.1' );
	test_assert_same( 'External Edit', $p_state3['text'] ?? '', 'Forced rollback restored External Edit' );
}
