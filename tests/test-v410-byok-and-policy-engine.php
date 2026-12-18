<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\BYOK_Provider_Manager;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\DataForSEO_Provider;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Optimization_Bundle_Compiler;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\Policy_Engine;
use WP_SEO_MCP\Security\Secret_Vault;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;
use WP_SEO_MCP\Tools\Tool_Update_Meta;

function run_v410_byok_and_policy_engine_tests(): void {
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
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	$adapter      = new Native_Adapter();
	$auth         = new Auth();
	$policy       = new Policy_Engine();
	$guard        = new Guard( $auth, $policy );
	$logger       = new Audit_Logger( $adapter, $auth );
	$indexer      = new Content_Indexer( $guard, $adapter );
	$gsc_store    = new GSC_Store();
	$preflight    = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc_store );
	$kw_engine    = new Keyword_Intelligence_Engine( $gsc_store, $indexer, $adapter, $preflight );
	$df_provider  = new DataForSEO_Provider();
	$byok_manager = new BYOK_Provider_Manager();
	$byok_manager->register_provider( $df_provider );
	$kw_tool      = new Tool_Keyword_Research( $guard, $kw_engine, $byok_manager );

	// 1. byok_not_configured graceful fallback (no crash)
	$unconf = $kw_tool->handle( [ 'action' => 'enrich_metrics', 'keywords' => [ 'wordpress seo' ] ] );
	test_assert_true(
		! is_wp_error( $unconf ) && 'byok_not_configured' === ( $unconf['status'] ?? '' ),
		'V410.1: enrich_metrics returns byok_not_configured gracefully when no provider is set'
	);

	// 2. Secret_Vault encryption with context 'byok-dataforseo-v1' & zero credential leakage
	$saved_status = $df_provider->save_credentials( 'demo_login@example.com', 'super_secret_df_pass_123', [
		'daily_cap'   => 2,
		'monthly_cap' => 50,
		'enabled'     => true,
	] );
	test_assert_true( ! is_wp_error( $saved_status ) && true === ( $saved_status['configured'] ?? false ), 'V410.2: DataForSEO credentials encrypted and saved' );

	$raw_opt = get_option( DataForSEO_Provider::OPTION_KEY, [] );
	$raw_json = (string) wp_json_encode( $raw_opt );
	test_assert_true(
		false === strpos( $raw_json, 'super_secret_df_pass_123' )
		&& false === strpos( $raw_json, 'demo_login@example.com' ),
		'V410.3: stored DataForSEO option does not contain plaintext credentials'
	);
	$decrypted = Secret_Vault::decrypt( (array) ( $raw_opt['envelope'] ?? [] ), DataForSEO_Provider::VAULT_CONTEXT );
	test_assert_true( is_string( $decrypted ) && false !== strpos( $decrypted, 'super_secret_df_pass_123' ), 'V410.4: Secret_Vault decrypts with byok-dataforseo-v1 context' );

	// 3. Offline BYOK filter + 14-day metrics cache + 24-hour SERP cache + daily quota guardrail
	$api_calls = 0;
	add_filter(
		'wp_seo_mcp_byok_http_response',
		static function ( $pre, string $url, array $payload, string $provider_id ) use ( &$api_calls ) {
			$api_calls++;
			if ( false !== strpos( $url, 'search_volume' ) ) {
				return [
					'tasks' => [
						[
							'result' => [
								[ 'keyword' => 'wordpress seo', 'search_volume' => 12100, 'competition' => 0.42, 'keyword_difficulty' => 54, 'cpc' => 2.15 ],
							],
						],
					],
				];
			}
			return [
				'tasks' => [
					[
						'result' => [
							[
								'items' => [
									[ 'type' => 'organic', 'rank_group' => 1, 'url' => 'https://comp.com/seo', 'domain' => 'comp.com', 'title' => 'SEO Guide' ],
									[ 'type' => 'organic', 'rank_group' => 2, 'url' => 'https://comp2.com/seo', 'domain' => 'comp2.com', 'title' => 'WP SEO' ],
								],
							],
						],
					],
				],
			];
		},
		10,
		4
	);

	$m1 = $kw_tool->handle( [ 'action' => 'enrich_metrics', 'keywords' => [ 'wordpress seo' ], 'lang' => 'en' ] );
	test_assert_true(
		! is_wp_error( $m1 )
		&& false === ( $m1['cached'] ?? true )
		&& DataForSEO_Provider::METRICS_CACHE_TTL === ( $m1['cache_ttl'] ?? 0 )
		&& 12100 === ( $m1['items'][0]['search_volume'] ?? 0 ),
		'V410.5: enrich_metrics returns DataForSEO volume/KD/CPC with 14-day TTL'
	);

	$calls_after_m1 = $api_calls;
	$m2             = $kw_tool->handle( [ 'action' => 'enrich_metrics', 'keywords' => [ 'wordpress seo' ], 'lang' => 'en' ] );
	test_assert_true(
		! is_wp_error( $m2 ) && true === ( $m2['cached'] ?? false ) && $calls_after_m1 === $api_calls,
		'V410.6: enrich_metrics hits 14-day transient cache without consuming quota'
	);

	$s1 = $kw_tool->handle( [ 'action' => 'serp_overview', 'seed' => 'wordpress seo', 'lang' => 'en' ] );
	test_assert_true(
		! is_wp_error( $s1 )
		&& false === ( $s1['cached'] ?? true )
		&& DataForSEO_Provider::SERP_CACHE_TTL === ( $s1['cache_ttl'] ?? 0 )
		&& 2 === count( $s1['top_results'] ?? [] ),
		'V410.7: serp_overview returns top organic results with 24-hour TTL'
	);

	$calls_after_s1 = $api_calls;
	$s2             = $kw_tool->handle( [ 'action' => 'serp_overview', 'seed' => 'wordpress seo', 'lang' => 'en' ] );
	test_assert_true(
		! is_wp_error( $s2 ) && true === ( $s2['cached'] ?? false ) && $calls_after_s1 === $api_calls,
		'V410.8: serp_overview hits 24-hour transient cache'
	);

	// Quota exceeded on 3rd uncached call (daily_cap = 2)
	$quota_err = $kw_tool->handle( [ 'action' => 'enrich_metrics', 'keywords' => [ 'another uncached keyword' ], 'lang' => 'en' ] );
	test_assert_true(
		is_wp_error( $quota_err ) && 'mcp_byok_quota_exceeded' === $quota_err->get_error_code(),
		'V410.9: Cost Guardrail enforces daily_cap with mcp_byok_quota_exceeded'
	);

	// 4. Policy_Engine rules & Guard integration
	$GLOBALS['wp_test_posts'][5001] = new WP_Post( [
		'ID'          => 5001,
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_name'   => 'pricing',
		'post_title'  => 'Pricing',
	] );

	$policy->save_policies( [
		'protected_post_ids'            => [ 5001 ],
		'protected_terms'               => [ 'cornerstone', 'legal' ],
		'require_staging_for_protected' => true,
		'block_writes_on_protected'     => false,
		'forbid_url_slug_changes'       => true,
		'max_batch_operations'          => 10,
	] );

	$slug_eval = $guard->evaluate_policy( 'post_name', 5001 );
	test_assert_true( false === $slug_eval['allowed'] && 'policy_slug_change_forbidden' === $slug_eval['rule_code'], 'V410.10: forbid_url_slug_changes blocks slug edits' );

	$batch_eval = $guard->evaluate_policy( 'bulk_update', 0, [ 'batch_size' => 15 ] );
	test_assert_true( false === $batch_eval['allowed'] && 'policy_batch_limit_exceeded' === $batch_eval['rule_code'], 'V410.11: max_batch_operations blocks oversized batches' );

	$stage_eval = $guard->evaluate_policy( 'seo_meta', 5001 );
	test_assert_true( true === $stage_eval['allowed'] && true === $stage_eval['force_staging'] && 'policy_protected_force_staging' === $stage_eval['rule_code'], 'V410.12: require_staging_for_protected forces staging on protected post' );

	// block_writes_on_protected = true blocks Guard::validate_post_access($id, true)
	$policy->save_policies( [ 'block_writes_on_protected' => true ] );
	$blocked_write = $guard->validate_post_access( 5001, true );
	test_assert_true( is_wp_error( $blocked_write ) && 'policy_protected_write_blocked' === $blocked_write->get_error_code(), 'V410.13: block_writes_on_protected blocks Guard write access' );

	// 5. MCP_Resources wp-seo://seo/config exposes policy_rules & non-sensitive byok_status
	$resources = new MCP_Resources( $guard, $adapter, $logger, null, null, $byok_manager );
	$cfg       = $resources->read_resource( 'wp-seo://seo/config' );
	$cfg_text  = (string) ( $cfg['contents'][0]['text'] ?? '' );
	$cfg_data  = json_decode( $cfg_text, true );

	test_assert_true(
		is_array( $cfg_data )
		&& isset( $cfg_data['policy_rules']['forbid_url_slug_changes'] )
		&& isset( $cfg_data['byok_status']['dataforseo']['configured'] )
		&& true === ( $cfg_data['byok_status']['dataforseo']['configured'] ?? false ),
		'V410.14: wp-seo://seo/config exposes policy_rules and non-sensitive byok_status'
	);
	test_assert_true(
		false === strpos( $cfg_text, 'super_secret_df_pass_123' )
		&& false === strpos( $cfg_text, 'demo_login@example.com' )
		&& false === strpos( $cfg_text, 'ciphertext' ),
		'V410.15: wp-seo://seo/config never leaks BYOK credentials or encrypted envelopes'
	);

	// 6. Regression: live_safe Tool_Update_Meta on protected post forces staging (staged_for_approval)
	$policy->save_policies( [
		'protected_post_ids'            => [ 5001 ],
		'require_staging_for_protected' => true,
		'block_writes_on_protected'     => false,
		'max_batch_operations'          => 3,
	] );
	$update_meta_tool = new Tool_Update_Meta( $guard, $adapter, $logger );
	$staged_res       = $update_meta_tool->handle( [
		'post_id' => 5001,
		'title'   => 'Protected Pricing Title Updated',
	] );
	test_assert_true(
		! is_wp_error( $staged_res )
		&& 'live_safe' === ( $staged_res['mode'] ?? '' )
		&& 'staged_for_approval' === ( $staged_res['changes'][0]['status'] ?? '' ),
		'V410.16: live_safe Tool_Update_Meta on protected_post_ids forces staged_for_approval'
	);

	// 7. Regression: max_batch_operations (3) enforced in Optimization_Bundle_Compiler::lint_bundle() and Bulk_Job_Runner::create_job()
	$bundle_compiler = new Optimization_Bundle_Compiler( $guard, $adapter, $logger, $preflight );
	$too_many_ops    = [
		[ 'op_type' => 'seo_meta', 'post_id' => 5001, 'title' => 'T1' ],
		[ 'op_type' => 'seo_meta', 'post_id' => 5001, 'title' => 'T2' ],
		[ 'op_type' => 'seo_meta', 'post_id' => 5001, 'title' => 'T3' ],
		[ 'op_type' => 'seo_meta', 'post_id' => 5001, 'title' => 'T4' ],
	];
	$bundle_err = $bundle_compiler->lint_bundle( $too_many_ops );
	test_assert_true(
		is_wp_error( $bundle_err ) && 'policy_batch_limit_exceeded' === $bundle_err->get_error_code(),
		'V410.17: Optimization_Bundle_Compiler::lint_bundle enforces policy max_batch_operations'
	);

	$job_runner = new Bulk_Job_Runner( $guard, $adapter, $logger );
	$bulk_items = [
		[ 'post_id' => 5001, 'title' => 'B1' ],
		[ 'post_id' => 5001, 'title' => 'B2' ],
		[ 'post_id' => 5001, 'title' => 'B3' ],
		[ 'post_id' => 5001, 'title' => 'B4' ],
	];
	$bulk_err = $job_runner->create_job( Bulk_Job_Runner::JOB_BULK_META, $bulk_items );
	test_assert_true(
		is_wp_error( $bulk_err ) && 'policy_batch_limit_exceeded' === $bulk_err->get_error_code(),
		'V410.18: Bulk_Job_Runner::create_job enforces policy max_batch_operations'
	);

	// 8. DNS Pinning (CURLOPT_RESOLVE) in DataForSEO_Provider::send_api_request()
	$df_provider->update_settings( [ 'daily_cap' => 10 ] );
	unset( $GLOBALS['wp_test_filters']['wp_seo_mcp_byok_http_response'] );
	\WP_SEO_MCP\Integrations\Webhook_Dispatcher::set_dns_resolver(
		static fn( string $host ): array => 'api.dataforseo.com' === $host ? [ '104.26.10.228' ] : [ '127.0.0.1' ]
	);
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => (string) wp_json_encode( [
				'status_code' => 20000,
				'tasks'       => [
					[
						'status_code' => 20000,
						'result'      => [
							[ 'keyword' => 'pinned kw', 'search_volume' => 1200, 'cpc' => 1.5, 'competition' => 0.4 ],
						],
					],
				],
			] ),
		],
	];
	$hooks_before_df = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	$df_pinned       = $df_provider->get_keyword_metrics( [ 'pinned kw' ], 'en', 2840 );
	$hooks_after_df  = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	\WP_SEO_MCP\Integrations\Webhook_Dispatcher::set_dns_resolver( null );

	test_assert_true( ! is_wp_error( $df_pinned ) && 1200 === (int) ( $df_pinned['items'][0]['search_volume'] ?? 0 ), 'V410.19: DataForSEO fetch succeeds via wp_remote_post with DNS pinning' );
	test_assert_same( [ 'api.dataforseo.com:443:104.26.10.228' ], \WP_SEO_MCP\Integrations\Webhook_Dispatcher::get_last_pinned_resolve(), 'V410.20: DataForSEO pinned api.dataforseo.com:443:104.26.10.228' );
	test_assert_same( 1, (int) ( $GLOBALS['wp_test_http_calls'][0]['http_api_curl_hooks'] ?? 0 ) - $hooks_before_df, 'V410.21: http_api_curl pinning hook active during DataForSEO POST' );
	test_assert_same( $hooks_before_df, $hooks_after_df, 'V410.22: http_api_curl pinning hook cleaned up after DataForSEO POST' );
}
