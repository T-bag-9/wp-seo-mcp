<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Elementor_Text;
use WP_SEO_MCP\Tools\Tool_Gutenberg_Blocks;
use WP_SEO_MCP\Tools\Tool_Internal_Links_Manager;
use WP_SEO_MCP\Tools\Tool_Media_Alt;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_Schema_Graph;
use WP_SEO_MCP\Tools\Tool_SEO_Controls;
use WP_SEO_MCP\Tools\Tool_Update_Meta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission2_mutation_reliability_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [
			'manage_options'    => true,
			'edit_others_posts' => true,
			'edit_post'         => true,
			'manage_categories' => true,
			'unfiltered_html'   => true,
		],
	];
	wp_set_current_user( 1 );

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'               => true,
			'bound_user_id'         => 1,
			'execution_mode'        => 'live_safe',
			'allowed_post_types'    => [ 'post', 'page' ],
			'protect_page_builders' => true,
		]
	);

	// =========================================================================
	// 1. F-04: Audit_Logger strict_verify -> apply_mismatch & Human Recovery
	// =========================================================================
	$GLOBALS['wp_test_posts'][2001] = new WP_Post(
		[
			'ID'          => 2001,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Strict Verify Test Post',
			'post_name'   => 'strict-verify-post',
		]
	);

	$clean_adapter = new Native_Adapter();
	$clean_adapter->update_field( 2001, 'title', 'Original Title' );

	// Corrupt adapter: silently writes corrupted value on update_field.
	$corrupt_adapter = new class extends Native_Adapter {
		public bool $allow_clean_restore = false;

		public function update_field( int $post_id, string $field, string $value ): bool {
			if ( $this->allow_clean_restore ) {
				return parent::update_field( $post_id, $field, $value );
			}
			return parent::update_field( $post_id, $field, 'CORRUPTED_VALUE' );
		}
	};

	$auth           = new Auth();
	$guard          = new Guard( $auth );
	$corrupt_logger = new Audit_Logger( $corrupt_adapter, $auth );

	$mismatch_events = [];
	add_action(
		'wp_seo_mcp_write_verification_mismatch',
		static function ( int $pid, string $fk, int $lid, array $ver ) use ( &$mismatch_events ): void {
			$mismatch_events[] = [ 'post_id' => $pid, 'field_key' => $fk, 'log_id' => $lid, 'status' => $ver['status'] ?? '' ];
		},
		10,
		4
	);

	$staged_id = $corrupt_logger->record( 'update_seo_metadata', 2001, 'seo:title', 'Original Title', 'Expected New Title', Audit_Logger::STATUS_PENDING );
	$strict_res = $corrupt_logger->apply_staged( $staged_id, true );

	test_assert_error_code( 'mcp_write_verification_failed', $strict_res, 'M2.1: strict_verify returns mcp_write_verification_failed on mismatch' );
	$err_data = $strict_res->get_error_data();
	test_assert_same( Audit_Logger::STATUS_APPLY_MISMATCH, $err_data['log_status'] ?? '', 'M2.2: Error data reports apply_mismatch status' );
	test_assert_same( true, $err_data['requires_human_review'] ?? false, 'M2.3: Error data flags requires_human_review=true' );

	$row_after = $corrupt_logger->get_log( $staged_id );
	test_assert_same( Audit_Logger::STATUS_APPLY_MISMATCH, $row_after['status'] ?? '', 'M2.4: Log row persisted as apply_mismatch (never silently reset to pending)' );
	test_assert_same( 'Original Title', $row_after['old_value'] ?? '', 'M2.5: apply_mismatch row preserves original old_value for recovery' );
	test_assert_true( array_key_exists( 'locked_at', $row_after ) && null === $row_after['locked_at'], 'M2.6: apply_mismatch row clears locked_at' );
	test_assert_same( 'CORRUPTED_VALUE', $clean_adapter->get_field( 2001, 'title' ), 'M2.7: No automatic force-rollback overwrote live state' );

	// Cannot re-apply an apply_mismatch row as pending.
	$reapply_err = $corrupt_logger->apply_staged( $staged_id );
	test_assert_error_code( 'mcp_log_not_pending', $reapply_err, 'M2.8: apply_mismatch row cannot be re-applied as pending' );

	// prune_old_logs must NOT delete apply_mismatch rows (human review required).
	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'][ $staged_id ]['created_at'] = '2020-01-01 00:00:00';
	$pruned = $corrupt_logger->prune_old_logs( 1 );
	test_assert_same( 0, $pruned, 'M2.9: prune_old_logs preserves apply_mismatch rows' );
	test_assert_true( null !== $corrupt_logger->get_log( $staged_id ), 'M2.10: apply_mismatch row still exists after prune_old_logs' );

	// Non-forced rollback on apply_mismatch detects conflict (live='CORRUPTED_VALUE' !== new='Expected New Title') and keeps apply_mismatch.
	$nf_rb = $corrupt_logger->rollback( $staged_id, false );
	test_assert_error_code( 'mcp_rollback_conflict', $nf_rb, 'M2.11: Non-forced rollback on apply_mismatch detects conflict' );
	test_assert_same( Audit_Logger::STATUS_APPLY_MISMATCH, $corrupt_logger->get_log( $staged_id )['status'] ?? '', 'M2.12: Failed rollback on apply_mismatch restores apply_mismatch status (not applied)' );

	// Explicit human forced rollback on apply_mismatch restores Original Title and transitions to reverted.
	$corrupt_adapter->allow_clean_restore = true;
	$force_rb = $corrupt_logger->rollback( $staged_id, true );
	test_assert_same( true, $force_rb, 'M2.13: Explicit human force-rollback on apply_mismatch succeeds' );
	test_assert_same( Audit_Logger::STATUS_REVERTED, $corrupt_logger->get_log( $staged_id )['status'] ?? '', 'M2.14: Force-rollback transitions apply_mismatch -> reverted' );
	test_assert_same( 'Original Title', $clean_adapter->get_field( 2001, 'title' ), 'M2.15: Live post meta restored to Original Title' );

	// =========================================================================
	// 2. F-12: Elementor Atomic V4 e-image Alt Rollback Conflict Detection
	// =========================================================================
	$GLOBALS['wp_test_posts'][2002] = new WP_Post(
		[
			'ID'          => 2002,
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Atomic Image Page',
			'post_name'   => 'atomic-image-page',
		]
	);
	$atomic_data = [
		[
			'id'         => 'sec1',
			'elType'     => 'container',
			'settings'   => [],
			'elements'   => [
				[
					'id'         => 'img_atom_1',
					'elType'     => 'e-image',
					'widgetType' => 'e-image',
					'settings'   => [
						'alt' => [
							'$$type' => 'string',
							'value'  => 'Original Atomic Alt',
						],
					],
					'elements'   => [],
				],
			],
		],
	];
	update_post_meta( 2002, '_elementor_edit_mode', 'builder' );
	update_post_meta( 2002, '_elementor_data', wp_slash( (string) wp_json_encode( $atomic_data ) ) );

	$logger   = new Audit_Logger( $clean_adapter, $auth );
	$el_tool  = new Tool_Elementor_Text( $guard, $logger );
	$el_res   = $el_tool->handle(
		[
			'action'    => 'update_atomic_widget',
			'post_id'   => 2002,
			'widget_id' => 'img_atom_1',
			'alt'       => 'AI Updated Atomic Alt',
		]
	);
	test_assert_same( 'applied', $el_res['status'] ?? '', 'M2.16: Elementor Atomic e-image alt update applies in live_safe via Mutation_Bus' );
	test_assert_true( isset( $el_res['verification'] ), 'M2.17: Elementor Atomic live_safe update returns Read-After-Write verification' );
	$el_log_id = (int) ( $el_res['log_id'] ?? 0 );

	// Simulate manual human edit to the e-image alt after MCP applied it.
	Elementor_V2_Service::apply_atomic_widget_update( 2002, [ 'widget_id' => 'img_atom_1', 'alt' => 'Manual Human Alt Edit' ] );

	// Non-forced rollback MUST detect conflict (F-12 fix).
	$el_rb_conflict = $logger->rollback( $el_log_id, false );
	test_assert_error_code( 'mcp_rollback_conflict', $el_rb_conflict, 'M2.18: Non-forced rollback detects manual edit on Elementor Atomic e-image alt' );
	$live_atomic = Elementor_V2_Service::read_atomic_widget_state( 2002, 'img_atom_1' );
	test_assert_same( 'Manual Human Alt Edit', $live_atomic['alt'] ?? '', 'M2.19: Manual Atomic e-image alt preserved on conflict' );

	// Forced rollback restores Original Atomic Alt.
	$el_rb_force = $logger->rollback( $el_log_id, true );
	test_assert_same( true, $el_rb_force, 'M2.20: Forced rollback succeeds on Elementor Atomic e-image alt' );
	$live_atomic_after = Elementor_V2_Service::read_atomic_widget_state( 2002, 'img_atom_1' );
	test_assert_same( 'Original Atomic Alt', $live_atomic_after['alt'] ?? '', 'M2.21: Forced rollback restores Original Atomic Alt' );

	// =========================================================================
	// 3. F-05: Unified live_safe Execution via Mutation_Bus + Mismatch Hook
	// =========================================================================
	// 3a. Tool_Update_Meta fires wp_seo_mcp_write_verification_mismatch in live_safe on silent corruption.
	$corrupt_adapter->allow_clean_restore = false;
	$mismatch_events                      = [];
	$meta_tool_corrupt                    = new Tool_Update_Meta( $guard, $corrupt_adapter, $corrupt_logger );
	$meta_corrupt_res                     = $meta_tool_corrupt->handle( [ 'post_id' => 2001, 'description' => 'Clean Meta Desc' ] );
	test_assert_same( 'mismatch', $meta_corrupt_res['changes'][0]['verification']['status'] ?? '', 'M2.22: Tool_Update_Meta live_safe detects mismatch via execute_live_mutation' );
	test_assert_same( 1, count( $mismatch_events ), 'M2.23: Tool_Update_Meta live_safe fires wp_seo_mcp_write_verification_mismatch hook' );

	// 3b. Tool_Media_Alt live_safe goes through Mutation_Bus and returns verification.
	$GLOBALS['wp_test_posts'][2003] = new WP_Post(
		[
			'ID'          => 2003,
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'post_title'  => 'Hero Image',
		]
	);
	$media_tool = new Tool_Media_Alt( $guard, $logger );
	$media_res  = $media_tool->handle_update( [ 'attachment_id' => 2003, 'alt_text' => 'Unified Media Alt' ] );
	test_assert_same( 'applied', $media_res['status'] ?? '', 'M2.24: Tool_Media_Alt live_safe applies via Mutation_Bus' );
	test_assert_same( 'verified', $media_res['verification']['status'] ?? '', 'M2.25: Tool_Media_Alt live_safe returns verified status' );

	// 3c. Tool_Schema_Graph live_safe goes through Mutation_Bus and returns verification.
	$schema_tool = new Tool_Schema_Graph( $guard, $logger, $clean_adapter );
	$schema_res  = $schema_tool->handle(
		[
			'action'      => 'upsert_entity',
			'post_id'     => 2001,
			'entity_key'  => 'person_author',
			'schema_type' => 'Person',
			'fields'      => [ 'name' => 'Dr. Reza', 'jobTitle' => 'Lead Instructor' ],
		]
	);
	test_assert_same( 'applied', $schema_res['status'] ?? '', 'M2.26: Tool_Schema_Graph live_safe applies via Mutation_Bus' );
	test_assert_same( 'verified', $schema_res['verification']['status'] ?? '', 'M2.27: Tool_Schema_Graph live_safe returns verified status' );

	// 3d. Tool_Gutenberg_Blocks live_safe goes through Mutation_Bus and returns verification.
	$GLOBALS['wp_test_posts'][2004] = new WP_Post(
		[
			'ID'           => 2004,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Gutenberg Post',
			'post_name'    => 'gutenberg-post',
			'post_content' => "<!-- wp:paragraph -->\n<p>Old paragraph about SEO architecture.</p>\n<!-- /wp:paragraph -->",
		]
	);
	$gb_tool = new Tool_Gutenberg_Blocks( $guard, $logger );
	$gb_res  = $gb_tool->execute(
		[
			'action'     => 'update_block',
			'post_id'    => 2004,
			'block_path' => '0',
			'text'       => 'Updated paragraph about SEO architecture.',
		]
	);
	test_assert_same( 'applied', $gb_res['status'] ?? '', 'M2.28: Tool_Gutenberg_Blocks live_safe applies via Mutation_Bus' );
	test_assert_same( 'verified_by_hash', $gb_res['verification']['status'] ?? '', 'M2.29: Tool_Gutenberg_Blocks live_safe returns verified_by_hash' );

	// 3e. Tool_Internal_Links_Manager live_safe goes through Mutation_Bus and returns verification.
	$indexer    = new Content_Indexer( $guard, $clean_adapter );
	$link_eng   = new Internal_Link_Engine( $indexer );
	$il_tool    = new Tool_Internal_Links_Manager( $guard, $link_eng, $logger, $indexer );
	$il_res     = $il_tool->handle(
		[
			'action'         => 'apply_insert',
			'source_post_id' => 2004,
			'target_url'     => '/strict-verify-post/',
			'anchor_text'    => 'SEO architecture',
		]
	);
	test_assert_same( 'applied', $il_res['status'] ?? '', 'M2.30: Tool_Internal_Links_Manager live_safe applies via Mutation_Bus' );
	test_assert_same( 'verified_by_hash', $il_res['verification']['status'] ?? '', 'M2.31: Tool_Internal_Links_Manager live_safe returns verified_by_hash' );

	// 3f. Tool_Redirects live_safe goes through Mutation_Bus and returns verification.
	$redir_adapter = new RankMath_Redirect_Adapter();
	$redir_logger  = new Audit_Logger( $clean_adapter, $auth, $redir_adapter );
	$redir_tool    = new Tool_Redirects( $guard, $redir_logger, $redir_adapter, $clean_adapter, $indexer );
	$redir_res     = $redir_tool->handle(
		[
			'action'      => 'propose_redirect',
			'source_uri'  => '/legacy-mission2-old/',
			'target_url'  => 'https://example.com/strict-verify-post/',
			'header_code' => 301,
		]
	);
	test_assert_same( 'applied', $redir_res['status'] ?? '', 'M2.32: Tool_Redirects live_safe applies via Mutation_Bus' );
	test_assert_same( 'verified_by_hash', $redir_res['verification']['status'] ?? '', 'M2.33: Tool_Redirects live_safe returns verified_by_hash' );
	test_assert_true( (int) ( $redir_res['redirection_id'] ?? 0 ) > 0, 'M2.34: Tool_Redirects preserves integer redirection_id' );

	// 3g. Bulk_Job_Runner live_safe bulk_meta goes through Mutation_Bus, verifies, and fires mismatch hook on corruption.
	$mismatch_events = [];
	$bulk_runner     = new Bulk_Job_Runner( $guard, $corrupt_adapter, $corrupt_logger, $auth, $redir_adapter, $indexer, $link_eng );
	$job             = $bulk_runner->create_job(
		Bulk_Job_Runner::JOB_BULK_META,
		[ [ 'post_id' => 2001, 'focus_keyword' => 'unified bus keyword' ] ],
		false
	);
	$step = $bulk_runner->run_step( (string) ( $job['batch_id'] ?? '' ), 5 );
	test_assert_same( 'completed', $step['status'] ?? '', 'M2.35: Bulk_Job_Runner bulk_meta completes via execute_live_mutation' );
	test_assert_same( 'mismatch', $step['step_results'][0]['changes'][0]['verification']['status'] ?? '', 'M2.36: Bulk_Job_Runner bulk_meta reports Read-After-Write mismatch' );
	test_assert_same( 1, count( $mismatch_events ), 'M2.37: Bulk_Job_Runner bulk_meta fires wp_seo_mcp_write_verification_mismatch hook' );
}
