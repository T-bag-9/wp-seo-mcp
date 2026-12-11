<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\Gutenberg_Service;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Bulk_Operations;

function run_bulk_operations_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	$GLOBALS['wp_test_users'][2] = (object) [
		'ID'   => 2,
		'caps' => [ 'edit_post' => true ],
	];
	wp_set_current_user( 1 );

	$adapter  = new Native_Adapter();
	$redir    = new RankMath_Redirect_Adapter();
	$auth     = new Auth();
	$guard    = new Guard( $auth );
	$logger   = new Audit_Logger( $adapter, $auth, $redir );
	$indexer  = new Content_Indexer( $guard, $adapter );
	$engine   = new Internal_Link_Engine( $indexer );
	$runner   = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth, $redir, $indexer, $engine );
	$tool     = new Tool_Bulk_Operations( $guard, $runner, $logger );

	// Seed sample posts and images.
	for ( $pid = 801; $pid <= 804; $pid++ ) {
		$GLOBALS['wp_test_posts'][ $pid ] = new WP_Post(
			[
				'ID'           => $pid,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_name'    => 'bulk-post-' . $pid,
				'post_title'   => 'Bulk Post ' . $pid,
				'post_content' => '<p>Initial content for bulk post ' . $pid . '</p>',
			]
		);
	}
	update_post_meta( 804, '_edit_lock', time() . ':2' ); // Locked post for error isolation.

	$GLOBALS['wp_test_posts'][810] = new WP_Post( [ 'ID' => 810, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_title' => 'Img 1' ] );
	$GLOBALS['wp_test_posts'][811] = new WP_Post( [ 'ID' => 811, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/png', 'post_title' => 'Img 2' ] );
	update_post_meta( 810, '_wp_attachment_image_alt', 'Fresh Alt 810' );
	update_post_meta( 811, '_wp_attachment_image_alt', 'Fresh Alt 811' );

	// =========================================================================
	// 1. read_only dry_run allowed vs live write blocked + limits + scopes
	// =========================================================================
	update_option( 'wp_seo_mcp_settings', [ 'enabled' => true, 'bound_user_id' => 1, 'execution_mode' => 'read_only', 'allowed_post_types' => [ 'post', 'page' ] ] );
	$auth->set_client_context( 'tok_ro', [ 'read_only' ] );

	$sim = $tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_meta',
			'dry_run'  => true,
			'items'    => [
				[ 'post_id' => 801, 'title' => 'Simulated Title' ],
			],
		]
	);
	test_assert_same( 'simulated', $sim['status'] ?? '', 'dry_run=true allowed in read_only mode' );
	test_assert_same( 0, count( $GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] ), 'dry_run writes 0 rows to seo_mcp_logs' );
	test_assert_same( 0, count( $GLOBALS['wpdb']->tables['wp_seo_mcp_jobs'] ), 'dry_run writes 0 rows to seo_mcp_jobs' );

	$ro_write = $tool->handle( [ 'action' => 'create_job', 'job_type' => 'bulk_meta', 'dry_run' => false, 'items' => [ [ 'post_id' => 801, 'title' => 'X' ] ] ] );
	test_assert_error_code( 'mcp_insufficient_scope', $ro_write, 'read_only token blocked on create_job(dry_run=false)' );

	$auth->set_client_context( 'tok_full', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$ro_mode = $tool->handle( [ 'action' => 'create_job', 'job_type' => 'bulk_meta', 'dry_run' => false, 'items' => [ [ 'post_id' => 801, 'title' => 'X' ] ] ] );
	test_assert_error_code( 'mcp_read_only_mode', $ro_mode, 'create_job(dry_run=false) blocked when execution_mode=read_only' );

	update_option( 'wp_seo_mcp_settings', [ 'enabled' => true, 'bound_user_id' => 1, 'execution_mode' => 'live_safe', 'allowed_post_types' => [ 'post', 'page' ] ] );
	$too_many = array_fill( 0, 51, [ 'post_id' => 801, 'title' => 'T' ] );
	$limit_err = $tool->handle( [ 'action' => 'create_job', 'job_type' => 'bulk_meta', 'items' => $too_many ] );
	test_assert_error_code( 'mcp_bulk_limit_exceeded', $limit_err, 'create_job rejects > 50 items with mcp_bulk_limit_exceeded' );

	// =========================================================================
	// 2. Stepped Execution + Error Isolation + Pause/Resume + Cancel
	// =========================================================================
	$meta_job = $tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_meta',
			'items'    => [
				[ 'post_id' => 801, 'title' => 'Meta 801' ],
				[ 'post_id' => 802, 'title' => 'Meta 802' ],
				[ 'post_id' => 804, 'title' => 'Locked 804' ], // should isolate error
				[ 'post_id' => 9999, 'title' => 'Missing' ],   // should isolate error
				[ 'post_id' => 803, 'title' => 'Meta 803' ],
			],
		]
	);
	$b_meta = (string) ( $meta_job['batch_id'] ?? '' );
	test_assert_true( '' !== $b_meta, 'bulk_meta job created with batch_id' );

	$s1 = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $b_meta, 'step_size' => 2 ] );
	test_assert_same( 2, $s1['processed_items'] ?? 0, 'Step 1 processed 2 items' );
	test_assert_same( 'running', $s1['status'] ?? '', 'Job status is running after step 1' );

	$paused = $tool->handle( [ 'action' => 'pause_job', 'batch_id' => $b_meta ] );
	test_assert_same( 'paused', $paused['status'] ?? '', 'pause_job transitions status to paused' );
	$paused_err = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $b_meta ] );
	test_assert_error_code( 'mcp_job_paused', $paused_err, 'run_step blocked while job paused' );

	$resumed = $tool->handle( [ 'action' => 'resume_job', 'batch_id' => $b_meta ] );
	test_assert_same( 'running', $resumed['status'] ?? '', 'resume_job transitions status back to running' );

	$s2 = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $b_meta, 'step_size' => 2 ] );
	test_assert_same( 4, $s2['processed_items'] ?? 0, 'Step 2 reached 4 processed items (2 errors isolated)' );
	test_assert_same( 2, $s2['failed_items'] ?? 0, '2 invalid/locked items isolated without stopping batch' );

	$s3 = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $b_meta, 'step_size' => 2 ] );
	test_assert_same( 'completed', $s3['status'] ?? '', 'Step 3 completed 5-item job' );
	test_assert_same( 3, $s3['succeeded_items'] ?? 0, '3 valid items succeeded' );
	test_assert_same( 'Meta 803', $adapter->get_field( 803, 'title' ), 'Meta 803 saved' );

	// Cancel job test.
	$c_job = $tool->handle( [ 'action' => 'create_job', 'job_type' => 'bulk_media_alt', 'items' => [ [ 'attachment_id' => 810, 'alt_text' => 'Updated Alt 810' ] ] ] );
	$tool->handle( [ 'action' => 'cancel_job', 'batch_id' => $c_job['batch_id'] ] );
	$c_err = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $c_job['batch_id'] ] );
	test_assert_error_code( 'mcp_job_cancelled', $c_err, 'Cancelled job cannot run steps' );

	// =========================================================================
	// 3. bulk_alt_sync on Elementor & Gutenberg + rollback_batch
	// =========================================================================
	$GLOBALS['wp_test_posts'][820] = new WP_Post( [ 'ID' => 820, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'el-sync', 'post_title' => 'EL Sync', 'post_content' => '' ] );
	update_post_meta( 820, '_elementor_edit_mode', 'builder' );
	update_post_meta(
		820,
		'_elementor_data',
		wp_slash( (string) wp_json_encode( [ [ 'id' => 'el_img_1', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => [ 'image' => [ 'id' => 810, 'alt' => 'Stale EL Alt' ] ] ] ] ) )
	);

	$GLOBALS['wp_test_posts'][821] = new WP_Post(
		[
			'ID'           => 821,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'gb-sync',
			'post_title'   => 'GB Sync',
			'post_content' => '<!-- wp:image {"id":811} --><figure class="wp-block-image"><img src="https://example.com/2.png" alt="Stale GB Alt"/></figure><!-- /wp:image -->',
		]
	);

	$sync_job = $tool->handle( [ 'action' => 'create_job', 'job_type' => 'bulk_alt_sync', 'items' => [ [ 'post_id' => 820 ], [ 'post_id' => 821 ] ] ] );
	$sync_run = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $sync_job['batch_id'], 'step_size' => 5 ] );
	test_assert_same( 2, $sync_run['succeeded_items'] ?? 0, 'bulk_alt_sync succeeded for Elementor and Gutenberg pages' );
	test_assert_same( 'Fresh Alt 810', ( Elementor_V2_Service::get_image_alt_map( 820 ) )['el_img_1'] ?? '', 'Elementor image alt synced' );
	test_assert_same( 'Fresh Alt 811', ( Gutenberg_Service::get_image_alt_map( 821 ) )['0'] ?? '', 'Gutenberg image alt synced' );

	$rb_sync = $tool->handle( [ 'action' => 'rollback_batch', 'batch_id' => $sync_job['batch_id'] ] );
	test_assert_same( 2, $rb_sync['reverted_count'] ?? 0, 'rollback_batch reverted both Elementor and Gutenberg alt_sync' );
	test_assert_same( 'Stale EL Alt', ( Elementor_V2_Service::get_image_alt_map( 820 ) )['el_img_1'] ?? '', 'Elementor alt restored after rollback_batch' );
	test_assert_same( 'Stale GB Alt', ( Gutenberg_Service::get_image_alt_map( 821 ) )['0'] ?? '', 'Gutenberg alt restored after rollback_batch' );

	// =========================================================================
	// 4. bulk_redirects (protected /wp-admin, circular loop, rollback_batch)
	// =========================================================================
	$redir->insert_redirect( [ 'source_uri' => '/page-b', 'target_url' => '/page-a', 'header_code' => 301 ] );
	$red_job = $tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_redirects',
			'items'    => [
				[ 'source_uri' => '/wp-admin', 'target_url' => '/home', 'header_code' => 301 ],
				[ 'source_uri' => '/page-a', 'target_url' => '/page-b', 'header_code' => 301 ], // creates loop!
				[ 'source_uri' => '/old-landing', 'target_url' => '/new-landing', 'header_code' => 301 ],
			],
		]
	);
	$red_run = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $red_job['batch_id'], 'step_size' => 5 ] );
	test_assert_same( 'mcp_protected_source_uri', $red_run['step_results'][0]['code'] ?? '', 'bulk_redirects blocks /wp-admin' );
	test_assert_same( 'mcp_redirect_loop_detected', $red_run['step_results'][1]['code'] ?? '', 'bulk_redirects detects circular redirect loop A->B->A' );
	test_assert_same( 'applied', $red_run['step_results'][2]['outcome'] ?? '', 'bulk_redirects creates valid redirect' );

	$rb_red = $tool->handle( [ 'action' => 'rollback_batch', 'batch_id' => $red_job['batch_id'] ] );
	test_assert_same( 1, $rb_red['reverted_count'] ?? 0, 'rollback_batch removes created redirect' );

	// =========================================================================
	// 5. bulk_internal_links (3-link cap + LIFO rollback_batch on same post!)
	// =========================================================================
	$GLOBALS['wp_test_posts'][830] = new WP_Post(
		[
			'ID'           => 830,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'lifo-links',
			'post_title'   => 'LIFO Links Post',
			'post_content' => '<p>اولین عبارت هدف یک و دومین عبارت هدف دو و سومین عبارت هدف سه و چهارمین عبارت هدف چهار.</p>',
		]
	);

	// Verify dry_run enforces 3-link cap per post.
	$dry_cap = $tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_internal_links',
			'dry_run'  => true,
			'items'    => [
				[ 'source_post_id' => 830, 'target_url' => '/t1/', 'anchor_text' => 'هدف یک' ],
				[ 'source_post_id' => 830, 'target_url' => '/t2/', 'anchor_text' => 'هدف دو' ],
				[ 'source_post_id' => 830, 'target_url' => '/t3/', 'anchor_text' => 'هدف سه' ],
				[ 'source_post_id' => 830, 'target_url' => '/t4/', 'anchor_text' => 'هدف چهار' ],
			],
		]
	);
	test_assert_same( 3, $dry_cap['succeeded_items'] ?? 0, 'bulk_internal_links dry_run allows first 3 links' );
	test_assert_same( 'mcp_link_cap_reached', $dry_cap['results'][3]['code'] ?? '', 'bulk_internal_links dry_run blocks 4th link with mcp_link_cap_reached' );

	// Execute 2 sequential link inserts on post 830, then rollback_batch in LIFO order.
	$lnk_job = $tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_internal_links',
			'items'    => [
				[ 'source_post_id' => 830, 'target_url' => '/t1/', 'anchor_text' => 'هدف یک' ],
				[ 'source_post_id' => 830, 'target_url' => '/t2/', 'anchor_text' => 'هدف دو' ],
			],
		]
	);
	$lnk_run = $tool->handle( [ 'action' => 'run_step', 'batch_id' => $lnk_job['batch_id'], 'step_size' => 5 ] );
	test_assert_same( 2, $lnk_run['succeeded_items'] ?? 0, '2 sequential link inserts on same post succeeded' );

	$rb_lifo = $tool->handle( [ 'action' => 'rollback_batch', 'batch_id' => $lnk_job['batch_id'] ] );
	test_assert_same( 2, $rb_lifo['reverted_count'] ?? 0, 'LIFO rollback_batch reverted both sequential link inserts cleanly' );
	test_assert_same( 0, $rb_lifo['conflict_count'] ?? -1, 'LIFO rollback_batch produced zero false conflicts' );
	test_assert_same( '<p>اولین عبارت هدف یک و دومین عبارت هدف دو و سومین عبارت هدف سه و چهارمین عبارت هدف چهار.</p>', $GLOBALS['wp_test_posts'][830]->post_content, 'Original post_content fully restored after LIFO batch rollback' );

	// =========================================================================
	// 6. Staging approve_batch, reject_batch & rollback_batch conflict/force
	// =========================================================================
	update_option( 'wp_seo_mcp_settings', [ 'enabled' => true, 'bound_user_id' => 1, 'execution_mode' => 'staging', 'allowed_post_types' => [ 'post', 'page' ] ] );

	$stg_job1 = $tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_meta',
			'items'    => [
				[ 'post_id' => 801, 'title' => 'Staged 801' ],
				[ 'post_id' => 802, 'title' => 'Staged 802' ],
			],
		]
	);
	$tool->handle( [ 'action' => 'run_step', 'batch_id' => $stg_job1['batch_id'], 'step_size' => 5 ] );

	$app_res = $logger->approve_batch( (string) $stg_job1['batch_id'] );
	test_assert_same( 2, $app_res['success_count'] ?? 0, 'approve_batch applied both pending items' );
	test_assert_same( 'Staged 801', $adapter->get_field( 801, 'title' ), 'approve_batch updated post 801 title' );

	// Mutate post 802 externally -> conflict_count=1, then force=true reverts remaining.
	$adapter->update_field( 802, 'title', 'Manual Edit 802' );
	$rb_conf = $tool->handle( [ 'action' => 'rollback_batch', 'batch_id' => $stg_job1['batch_id'], 'force' => false ] );
	test_assert_same( 1, $rb_conf['reverted_count'] ?? 0, 'Non-forced rollback_batch reverted untouched post 801' );
	test_assert_same( 1, $rb_conf['conflict_count'] ?? 0, 'Non-forced rollback_batch flagged conflict on manually edited post 802' );

	$rb_frc = $tool->handle( [ 'action' => 'rollback_batch', 'batch_id' => $stg_job1['batch_id'], 'force' => true ] );
	test_assert_same( 1, $rb_frc['reverted_count'] ?? 0, 'Forced rollback_batch reverted conflicted post 802' );
	test_assert_same( 'Meta 802', $adapter->get_field( 802, 'title' ), 'Post 802 restored to previous Meta 802' );

	// reject_batch test.
	$stg_job2 = $tool->handle( [ 'action' => 'create_job', 'job_type' => 'bulk_meta', 'items' => [ [ 'post_id' => 801, 'title' => 'Reject Me' ] ] ] );
	$tool->handle( [ 'action' => 'run_step', 'batch_id' => $stg_job2['batch_id'] ] );
	$rej_res = $logger->reject_batch( (string) $stg_job2['batch_id'] );
	test_assert_same( 1, $rej_res['success_count'] ?? 0, 'reject_batch rejected staged item' );
}
