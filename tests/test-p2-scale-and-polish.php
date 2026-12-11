<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirection_Plugin_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\MCP\JsonRpc_Handler;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\Secret_Vault;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_Schema_Graph;
use WP_SEO_MCP\Tools\Tool_Update_Meta;

function run_p2_scale_and_polish_tests(): void {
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

	$tok = Auth::create_scoped_token_record( 'P2 Bot', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ], 30 );
	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'api_tokens'         => [ $tok['record'] ],
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
			'rate_limit_per_min' => 2,
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );

	// =========================================================================
	// P2.1a: Redirect_Adapter::redirect_exists() scales beyond 200 active rules
	// =========================================================================
	$rm_redir  = new RankMath_Redirect_Adapter();
	$red_redir = new Redirection_Plugin_Adapter();

	$rm_redir->insert_redirect( [ 'source_uri' => '/legacy-rule-001', 'target_url' => 'https://example.com/dest-1', 'header_code' => 301 ] );
	$red_redir->insert_redirect( [ 'source_uri' => '/legacy-red-001', 'target_url' => 'https://example.com/dest-1', 'header_code' => 301 ] );
	for ( $i = 2; $i <= 230; $i++ ) {
		$rm_redir->insert_redirect( [ 'source_uri' => '/filler-rm-' . $i, 'target_url' => 'https://example.com/x', 'header_code' => 301 ] );
		$red_redir->insert_redirect( [ 'source_uri' => '/filler-red-' . $i, 'target_url' => 'https://example.com/x', 'header_code' => 301 ] );
	}
	test_assert_true( $rm_redir->redirect_exists( '/legacy-rule-001/' ), 'P2.1a: RankMath_Redirect_Adapter::redirect_exists() finds rule #1 among 230 active redirects' );
	test_assert_true( ! $rm_redir->redirect_exists( '/never-existed-999' ), 'P2.1a: RankMath_Redirect_Adapter::redirect_exists() returns false for absent URI' );
	test_assert_true( $red_redir->redirect_exists( '/legacy-red-001/' ), 'P2.1a: Redirection_Plugin_Adapter::redirect_exists() finds rule #1 among 230 active redirects' );
	test_assert_true( ! $red_redir->redirect_exists( '/never-existed-999' ), 'P2.1a: Redirection_Plugin_Adapter::redirect_exists() returns false for absent URI' );

	// =========================================================================
	// P2.1b: GSC_Store SQL GROUP BY query_metrics() & single-row get_sync_status()
	// =========================================================================
	$store = new GSC_Store();
	$GLOBALS['wpdb']->insert(
		$store->get_table_name(),
		[
			'metric_date'    => '2026-11-01',
			'dimension_type' => 'page',
			'url_hash'       => md5( '/p2-page' ),
			'page_url'       => 'https://example.com/p2-page/',
			'post_id'        => 1201,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 15,
			'impressions'    => 100,
			'ctr'            => 0.15,
			'position'       => 2.0,
			'synced_at'      => '2026-11-05 10:00:00',
		]
	);
	$GLOBALS['wpdb']->insert(
		$store->get_table_name(),
		[
			'metric_date'    => '2026-11-02',
			'dimension_type' => 'page',
			'url_hash'       => md5( '/p2-page' ),
			'page_url'       => 'https://example.com/p2-page/',
			'post_id'        => 1201,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 25,
			'impressions'    => 300,
			'ctr'            => 0.0833,
			'position'       => 6.0,
			'synced_at'      => '2026-11-06 12:00:00',
		]
	);
	$agg_page = $store->query_metrics( [ 'dimension_type' => 'page', 'start_date' => '2026-11-01', 'end_date' => '2026-11-10' ] );
	test_assert_same( 1, count( $agg_page ), 'P2.1b: SQL GROUP BY aggregates 2 daily page rows into 1' );
	test_assert_same( 40, $agg_page[0]['clicks'] ?? 0, 'P2.1b: SQL SUM(clicks) = 40' );
	test_assert_same( 400, $agg_page[0]['impressions'] ?? 0, 'P2.1b: SQL SUM(impressions) = 400' );
	test_assert_same( 5.0, $agg_page[0]['position'] ?? 0.0, 'P2.1b: SQL weighted average position = 5.0' );

	$sync_st = $store->get_sync_status();
	test_assert_same( 2, $sync_st['total_rows'] ?? -1, 'P2.1b: SQL get_sync_status returns total_rows=2' );
	test_assert_same( 1, $sync_st['distinct_pages'] ?? -1, 'P2.1b: SQL get_sync_status returns distinct_pages=1' );
	test_assert_same( 0, $sync_st['distinct_queries'] ?? -1, 'P2.1b: SQL get_sync_status ignores empty query_hash' );
	test_assert_same( '2026-11-01', $sync_st['earliest_date'] ?? '', 'P2.1b: SQL get_sync_status earliest_date' );
	test_assert_same( '2026-11-02', $sync_st['latest_date'] ?? '', 'P2.1b: SQL get_sync_status latest_date' );

	// =========================================================================
	// P2.1c: Content_Indexer::get_index_status() SQL GROUP BY editor_type
	// =========================================================================
	$indexer = new Content_Indexer( $guard, $adapter );
	$GLOBALS['wp_test_posts'][1201] = new WP_Post( [ 'ID' => 1201, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p2-page', 'post_title' => 'P2 Classic', 'post_content' => '<p>Classic text</p>' ] );
	$GLOBALS['wp_test_posts'][1202] = new WP_Post( [ 'ID' => 1202, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p2-gb', 'post_title' => 'P2 Gutenberg', 'post_content' => '<!-- wp:paragraph --><p>GB text</p><!-- /wp:paragraph -->' ] );
	$indexer->index_post( $GLOBALS['wp_test_posts'][1201], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][1202], true );
	$idx_st = $indexer->get_index_status();
	test_assert_same( 2, $idx_st['indexed_posts'] ?? -1, 'P2.1c: get_index_status reports indexed_posts=2 via SQL GROUP BY' );
	test_assert_same( 1, $idx_st['editors']['classic'] ?? -1, 'P2.1c: get_index_status counts classic=1' );
	test_assert_same( 1, $idx_st['editors']['gutenberg'] ?? -1, 'P2.1c: get_index_status counts gutenberg=1' );

	// =========================================================================
	// P2.2a: Secret_Vault AES-256-GCM nonce/tag length check
	// =========================================================================
	if ( function_exists( 'openssl_decrypt' ) ) {
		$bad_gcm = [
			'cipher'     => 'aes-256-gcm',
			'nonce'      => base64_encode( 'short' ),
			'tag'        => base64_encode( 'short-tag' ),
			'ciphertext' => base64_encode( 'ciphertext' ),
		];
		test_assert_error_code( 'mcp_vault_corrupt_envelope', Secret_Vault::decrypt( $bad_gcm, 'gsc-v1' ), 'P2.2a: Secret_Vault rejects short AES-256-GCM nonce/tag cleanly' );
	}

	// =========================================================================
	// P2.2b: Tool_Update_Meta canonical validation & Tool_Redirects target URL check
	// =========================================================================
	$auth->set_client_context( 'tok_p2_full', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$meta_tool = new Tool_Update_Meta( $guard, $adapter, $logger );
	$adapter->update_field( 1201, 'canonical', 'https://example.com/keep-me/' );
	test_assert_error_code( 'mcp_invalid_canonical', $meta_tool->handle( [ 'post_id' => 1201, 'canonical' => 'javascript:alert(1)' ] ), 'P2.2b: Tool_Update_Meta rejects javascript: canonical' );
	test_assert_error_code( 'mcp_invalid_canonical', $meta_tool->handle( [ 'post_id' => 1201, 'canonical' => '//evil.com/spoof' ] ), 'P2.2b: Tool_Update_Meta rejects protocol-relative // canonical' );
	test_assert_same( 'https://example.com/keep-me/', $adapter->get_field( 1201, 'canonical' ), 'P2.2b: invalid canonical does NOT silently clear existing canonical' );

	$clear_can = $meta_tool->handle( [ 'post_id' => 1201, 'canonical' => '' ] );
	test_assert_same( 'applied', $clear_can['changes'][0]['status'] ?? '', 'P2.2b: explicit empty string still clears canonical' );

	$redir_tool = new Tool_Redirects( $guard, $logger, $rm_redir );
	test_assert_error_code( 'mcp_invalid_target_url', $redir_tool->handle( [ 'action' => 'propose_redirect', 'source_uri' => '/bad-t1', 'target_url' => '//evil.com/phish' ] ), 'P2.2b: Tool_Redirects rejects protocol-relative // target_url' );
	test_assert_error_code( 'mcp_invalid_target_url', $redir_tool->handle( [ 'action' => 'propose_redirect', 'source_uri' => '/bad-t2', 'target_url' => 'javascript:alert(1)' ] ), 'P2.2b: Tool_Redirects rejects javascript: target_url' );

	// Staging in-batch redirect loop detection in Bulk_Job_Runner.
	$opts = get_option( 'wp_seo_mcp_settings' );
	$opts['execution_mode'] = 'staging';
	update_option( 'wp_seo_mcp_settings', $opts );
	$runner    = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth, $rm_redir, $indexer );
	$loop_job  = $runner->create_job(
		Bulk_Job_Runner::JOB_BULK_REDIRECTS,
		[
			[ 'source_uri' => '/stg-a', 'target_url' => '/stg-b', 'header_code' => 301 ],
			[ 'source_uri' => '/stg-b', 'target_url' => '/stg-a', 'header_code' => 301 ],
		]
	);
	$loop_step = $runner->run_step( (string) $loop_job['batch_id'], 5 );
	test_assert_same( 'staged', $loop_step['step_results'][0]['outcome'] ?? '', 'P2.2b: first staging redirect succeeds' );
	test_assert_same( 'mcp_redirect_loop_detected', $loop_step['step_results'][1]['code'] ?? '', 'P2.2b: second staging redirect caught as in-batch circular loop' );

	// =========================================================================
	// P2.2c: JSON-RPC Batch rate-limit weight (rate_limit_per_min=2, batch of 3 -> rejected)
	// =========================================================================
	$reg     = new Tool_Registry();
	$rpc     = new JsonRpc_Handler( $reg, $auth, new MCP_Resources( $guard, $adapter, $logger ) );
	$req_rl  = new WP_REST_Request( [ 'X-SEO-MCP-Key' => $tok['raw'] ] );
	test_assert_true( true === $auth->check_permission( $req_rl ), 'P2.2c: initial auth consumes 1 rate-limit unit' );
	$batch3 = $rpc->handle(
		[
			[ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ],
			[ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping' ],
			[ 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping' ],
		]
	);
	test_assert_same( -32029, $batch3['error']['code'] ?? 0, 'P2.2c: 3-item batch exceeds rate_limit_per_min=2 with -32029' );

	// =========================================================================
	// P2.3: Cannibalization URL/Persian normalization + Prompt + Schema desc + Version + Uninstall
	// =========================================================================
	$cannib_client = new class extends GSC_Client {
		public function is_configured(): bool {
			return true;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			return [
				[ 'keys' => [ 'آموزش سئو', 'https://example.com/seo/' ], 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 4.0 ],
				[ 'keys' => [ 'آموزش سئو', 'https://example.com/seo' ], 'clicks' => 5, 'impressions' => 50, 'ctr' => 0.1, 'position' => 5.0 ],
			];
		}
	};
	$gsc_opp    = new Tool_GSC_Opportunities( $cannib_client, $logger, $store, $guard, $adapter, $indexer );
	$cannib_res = $gsc_opp->handle( [ 'action' => 'cannibalization', 'days' => 28, 'min_impressions' => 10 ] );
	test_assert_same( 0, $cannib_res['count'] ?? -1, 'P2.3: trailing-slash variants of same URL do NOT trigger false cannibalization' );

	$sg_reg = new Tool_Registry();
	( new Tool_Schema_Graph( $guard, $logger, $adapter ) )->register( $sg_reg );
	$sg_desc = (string) ( $sg_reg->get_definitions()[0]['description'] ?? '' );
	test_assert_true( false === stripos( $sg_desc, 'rank_math' ), 'P2.3: manage_schema_graph description is adapter-neutral (no rank_math/json_ld hardcode)' );

	$resources = new MCP_Resources( $guard, $adapter, $logger );
	$prompt    = $resources->get_prompt( 'seo_page_audit', [ 'post_id' => 1201 ] );
	test_assert_true( false !== strpos( (string) ( $prompt['messages'][0]['content']['text'] ?? '' ), 'diagnose_page' ), 'P2.3: seo_page_audit prompt leads with diagnose_page' );

	// Report_Generator preserves decryption_error in executive_health.
	update_option(
		GSC_Store::CONFIG_OPTION_KEY,
		[
			'site_url'        => 'https://example.com/',
			'client_email'    => 'bot@example.com',
			'cipher'          => 'sodium_secretbox',
			'nonce'           => base64_encode( 'bad' ),
			'tag'             => '',
			'ciphertext'      => base64_encode( 'bad' ),
			'key_fingerprint' => '0000000000000000',
		],
		false
	);
	$rep_gen  = new Report_Generator( $guard, $adapter, $logger, null, $indexer, null, $store );
	$exec_rep = $rep_gen->generate( 'executive_health', 'json' );
	test_assert_true( true === ( $exec_rep['data']['gsc_connection']['decryption_error'] ?? false ), 'P2.3: Report_Generator preserves decryption_error in executive_health' );
	delete_option( GSC_Store::CONFIG_OPTION_KEY );

	test_assert_true( version_compare( WP_SEO_MCP_VERSION, '1.8.1', '>=' ), 'P2.4: WP_SEO_MCP_VERSION >= 1.8.1' );

	$uninstall_src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_log_locks' ), 'P2.4: uninstall.php cleans up wp_seo_mcp_log_locks option' );
}
