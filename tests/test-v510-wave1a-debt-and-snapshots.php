<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Regression_Guard_Service;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_CWV;
use WP_SEO_MCP\Tools\Tool_Redirects;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_v510_wave1a_debt_and_snapshots_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [
			'manage_options'    => true,
			'edit_others_posts' => true,
			'edit_posts'        => true,
			'edit_post'         => true,
			'unfiltered_html'   => true,
		],
	];
	wp_set_current_user( 1 );

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page', 'product' ],
		],
		false
	);
	update_option( 'blog_public', '1' );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );
	$indexer = new Content_Indexer( $guard, $adapter );

	// =========================================================================
	// 1. DB 2.4.0 DDL & Uninstall Contract for wp_seo_mcp_snapshots
	// =========================================================================
	test_assert_true( version_compare( WP_SEO_MCP_DB_VERSION, '2.4.0', '>=' ), 'W1A.1: WP_SEO_MCP_DB_VERSION >= 2.4.0' );

	\WP_SEO_MCP\activate_plugin();
	$ddl_joined = implode( "\n", $GLOBALS['wpdb']->last_ddl );
	test_assert_true( false !== strpos( $ddl_joined, 'seo_mcp_snapshots' ), 'W1A.2: activate_plugin creates wp_seo_mcp_snapshots table via dbDelta' );

	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'seo_mcp_snapshots' ), 'W1A.3: uninstall.php drops wp_seo_mcp_snapshots table' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_byok_psi' ), 'W1A.4: uninstall.php deletes wp_seo_mcp_byok_psi option' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_regression_baseline_' ), 'W1A.5: uninstall.php cleans up legacy regression baseline options' );

	// =========================================================================
	// 2. internal_link:rewrite End-to-End (Stage -> Approve -> Verify -> Rollback)
	//    + Boundary-Safe href replacement + Elementor Support + Cursor Pagination
	// =========================================================================
	$mock_redirects = new class() implements Redirect_Adapter_Interface {
		public function get_provider_name(): string { return 'mock_redirects'; }
		public function supports_404_logs(): bool { return false; }
		public function get_404_logs( int $limit ): array { return []; }
		public function supports_redirects(): bool { return true; }
		public function get_active_redirects( int $limit = 200 ): array {
			return [
				[ 'id' => 1, 'patterns' => [ '/shop' ], 'url_to' => '/store/', 'header_code' => 301 ],
				[ 'id' => 2, 'patterns' => [ '/legacy-course/' ], 'url_to' => '/course-v2/', 'header_code' => 301 ],
				[ 'id' => 3, 'patterns' => [ '/course-v2/' ], 'url_to' => '/courses/ielts/', 'header_code' => 301 ],
			];
		}
		public function redirect_exists( string $source_uri ): bool { return false; }
		public function insert_redirect( array $payload ) { return 1; }
		public function rollback_redirect( string $redirect_ref ): bool { return true; }
	};

	// Post 1: Classic/Gutenberg HTML with prefix collision (/shop vs /shop-item + prose "/shop")
	$GLOBALS['wp_test_posts'][9501] = new WP_Post(
		[
			'ID'           => 9501,
			'post_title'   => 'صفحه فروشگاه تست',
			'post_content' => '<p>متن عادی حاوی /shop و <a href="/shop">فروشگاه</a> و <a href="/shop-item">محصول خاص</a>.</p>',
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_name'    => 'store-test-post',
		]
	);

	// Post 2: Elementor page with widget link.url + rich-text editor + V4 atomic link
	$GLOBALS['wp_test_posts'][9502] = new WP_Post(
		[
			'ID'           => 9502,
			'post_title'   => 'برگه المنتور دوره',
			'post_content' => '',
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_name'    => 'elementor-course-page',
		]
	);
	$elementor_json = (string) wp_json_encode(
		[
			[
				'id'       => 'sec1',
				'elType'   => 'container',
				'settings' => [],
				'elements' => [
					[
						'id'         => 'btn1',
						'elType'     => 'widget',
						'widgetType' => 'button',
						'settings'   => [
							'text' => 'ثبت‌نام',
							'link' => [ 'url' => '/legacy-course/' ],
						],
					],
					[
						'id'         => 'txt1',
						'elType'     => 'widget',
						'widgetType' => 'text-editor',
						'settings'   => [
							'editor' => '<p>مشاهده <a href="/shop">فروشگاه</a> و <a href="/shop-item">کالا</a></p>',
						],
					],
					[
						'id'         => 'v4lnk',
						'elType'     => 'widget',
						'widgetType' => 'e-button',
						'settings'   => [
							'link' => [
								'$$type' => 'link',
								'value'  => [
									'destination' => [ '$$type' => 'url', 'value' => '/legacy-course/' ],
								],
							],
						],
					],
				],
			],
		],
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
	update_post_meta( 9502, '_elementor_data', wp_slash( $elementor_json ) );

	// Post 3: Extra post for cursor pagination test
	$GLOBALS['wp_test_posts'][9503] = new WP_Post(
		[
			'ID'           => 9503,
			'post_title'   => 'مقاله سوم',
			'post_content' => '<p>لینک <a href="/legacy-course/">دوره</a></p>',
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_name'    => 'third-post',
		]
	);

	$redir_tool = new Tool_Redirects( $guard, $logger, $mock_redirects, $adapter, $indexer );

	// Cursor pagination: page 1 (limit 2 -> posts 9501, 9502)
	$page1 = $redir_tool->handle(
		[
			'action'  => 'repair_internal_redirect_graph',
			'dry_run' => false,
			'limit'   => 2,
			'cursor'  => 1,
		]
	);
	test_assert_true( ! is_wp_error( $page1 ), 'W1A.6: repair_internal_redirect_graph page 1 succeeds' );
	test_assert_same( 1, (int) ( $page1['cursor'] ?? 0 ), 'W1A.7: Returns cursor=1' );
	test_assert_same( 2, (int) ( $page1['next_cursor'] ?? 0 ), 'W1A.8: Returns next_cursor=2 when more posts exist' );
	test_assert_same( true, $page1['has_more'] ?? false, 'W1A.9: Returns has_more=true on page 1' );
	test_assert_same( 2, count( (array) ( $page1['staged_log_ids'] ?? [] ) ), 'W1A.10: Stages rewrites for both Classic/Gutenberg post 9501 and Elementor page 9502' );

	// Cursor pagination: page 2 (limit 2 -> post 9503)
	$page2 = $redir_tool->handle(
		[
			'action'  => 'repair_internal_redirect_graph',
			'dry_run' => true,
			'limit'   => 2,
			'cursor'  => 2,
		]
	);
	test_assert_same( 1, (int) ( $page2['posts_scanned'] ?? 0 ), 'W1A.11: Page 2 scans remaining post 9503' );
	test_assert_same( false, $page2['has_more'] ?? true, 'W1A.12: Page 2 has_more=false' );
	test_assert_same( null, array_key_exists( 'next_cursor', $page2 ) ? $page2['next_cursor'] : 'missing', 'W1A.13: Page 2 next_cursor=null' );

	// Approve staged log for Post 9501 (Classic/Gutenberg) via Audit_Logger -> Mutation_Bus!
	$log_id_classic = (int) $page1['staged_log_ids'][0];
	$app_classic    = $logger->apply_staged( $log_id_classic );
	test_assert_true( true === $app_classic, 'W1A.14: Approving staged internal_link:rewrite on post_content succeeds via Mutation_Bus' );
	$live_classic = (string) get_post( 9501 )->post_content;
	test_assert_true( false !== strpos( $live_classic, 'href="/store/"' ), 'W1A.15: Rewrites exact href="/shop" to href="/store/"' );
	test_assert_true( false !== strpos( $live_classic, 'href="/shop-item"' ), 'W1A.16: Does NOT corrupt prefix-colliding href="/shop-item"' );
	test_assert_true( false !== strpos( $live_classic, 'حاوی /shop و' ), 'W1A.17: Does NOT corrupt plain prose containing /shop' );

	// Rollback Post 9501
	$rb_classic = $logger->rollback( $log_id_classic );
	test_assert_true( true === $rb_classic, 'W1A.18: Rollback of internal_link:rewrite on post_content succeeds' );
	test_assert_true( false !== strpos( (string) get_post( 9501 )->post_content, 'href="/shop"' ), 'W1A.19: Rollback restores original href="/shop"' );

	// Approve staged log for Post 9502 (Elementor _elementor_data) via Audit_Logger -> Mutation_Bus!
	$log_id_el = (int) $page1['staged_log_ids'][1];
	$app_el    = $logger->apply_staged( $log_id_el );
	test_assert_true( true === $app_el, 'W1A.20: Approving staged internal_link:rewrite on Elementor _elementor_data succeeds via Mutation_Bus' );
	$live_el_raw     = (string) get_post_meta( 9502, '_elementor_data', true );
	$live_el_decoded = json_decode( $live_el_raw, true );
	test_assert_true( is_array( $live_el_decoded ), 'W1A.21: Rewritten _elementor_data remains valid JSON' );
	test_assert_same( '/courses/ielts/', $live_el_decoded[0]['elements'][0]['settings']['link']['url'] ?? '', 'W1A.22: Flattens Elementor classic button link.url chain' );
	test_assert_true( false !== strpos( (string) ( $live_el_decoded[0]['elements'][1]['settings']['editor'] ?? '' ), 'href="/store/"' ), 'W1A.23: Rewrites href inside Elementor text-editor widget' );
	test_assert_true( false !== strpos( (string) ( $live_el_decoded[0]['elements'][1]['settings']['editor'] ?? '' ), 'href="/shop-item"' ), 'W1A.24: Preserves /shop-item inside Elementor text-editor widget' );
	test_assert_same( '/courses/ielts/', $live_el_decoded[0]['elements'][2]['settings']['link']['value']['destination']['value'] ?? '', 'W1A.25: Flattens Elementor V4 atomic link destination' );

	// Rollback Elementor post 9502
	$rb_el = $logger->rollback( $log_id_el );
	test_assert_true( true === $rb_el, 'W1A.26: Rollback of internal_link:rewrite on Elementor _elementor_data succeeds' );
	$restored_el = json_decode( (string) get_post_meta( 9502, '_elementor_data', true ), true );
	test_assert_same( '/legacy-course/', $restored_el[0]['elements'][0]['settings']['link']['url'] ?? '', 'W1A.27: Elementor rollback restores original button link.url' );

	// =========================================================================
	// 3. Regression_Guard_Service: No False-Positive missing_posts on New Posts
	// =========================================================================
	$sh_tool = new Tool_Site_Health( $guard, $adapter, $logger );
	$snap_r  = $sh_tool->handle(
		[
			'action'      => 'regression_guard',
			'guard_mode'  => 'snapshot',
			'snapshot_id' => 'release_v510',
			'limit'       => 2,
		]
	);
	test_assert_true( ! is_wp_error( $snap_r ) && 'snapshots_table' === ( $snap_r['storage'] ?? '' ), 'W1A.28: regression_guard persists baseline to wp_seo_mcp_snapshots' );
	test_assert_same( 2, (int) ( $snap_r['posts_captured'] ?? 0 ), 'W1A.29: Captures deterministic first 2 posts by ID ASC (9501, 9502)' );

	// Publish 3 brand-new posts that would have shifted a limit=2 query window!
	foreach ( [ 9601, 9602, 9603 ] as $new_id ) {
		$GLOBALS['wp_test_posts'][ $new_id ] = new WP_Post(
			[
				'ID'          => $new_id,
				'post_title'  => 'پست جدید ' . $new_id,
				'post_status' => 'publish',
				'post_type'   => 'post',
				'post_name'   => 'new-post-' . $new_id,
			]
		);
	}
	$verify_after_new = $sh_tool->handle(
		[
			'action'      => 'regression_guard',
			'guard_mode'  => 'verify',
			'snapshot_id' => 'release_v510',
			'limit'       => 2,
		]
	);
	test_assert_true( ! is_wp_error( $verify_after_new ) && true === ( $verify_after_new['passed'] ?? false ), 'W1A.30: Publishing new posts does NOT trigger false-positive missing_posts regression' );
	test_assert_same( 0, count( (array) ( $verify_after_new['missing_posts'] ?? [ 1 ] ) ), 'W1A.31: missing_posts remains 0 when baselined posts are still published' );

	// =========================================================================
	// 4. Snapshot_Store Migration & Retention Pruning (run_daily_retention)
	// =========================================================================
	$snap_store = new Snapshot_Store();
	update_option(
		'wp_seo_mcp_cwv_history',
		[
			md5( 'https://example.com/legacy-cwv/|mobile' ) => [
				[
					'recorded_at' => gmdate( 'c', time() - 86400 ),
					'date'        => gmdate( 'Y-m-d', time() - 86400 ),
					'post_id'     => 9501,
					'url'         => 'https://example.com/legacy-cwv/',
					'strategy'    => 'mobile',
					'field_data'  => [ 'available' => false ],
					'lab_data'    => [ 'performance' => 77 ],
				],
			],
		],
		false
	);
	update_option(
		'wp_seo_mcp_regression_baseline_legacy_snap',
		[
			'captured_at'     => gmdate( 'c', time() - 86400 ),
			'blog_public'     => '1',
			'posts'           => [ 9501 => [ 'slug' => 'store-test-post', 'url_path' => '/store-test-post/', 'noindex' => false, 'canonical' => '' ] ],
			'duplicate_slugs' => [],
		],
		false
	);
	$mig = $snap_store->migrate_legacy_options();
	test_assert_same( 1, (int) $mig['cwv_migrated'], 'W1A.32: migrate_legacy_options migrates legacy CWV history option' );
	test_assert_same( 1, (int) $mig['regression_migrated'], 'W1A.33: migrate_legacy_options migrates legacy regression baseline option' );
	test_assert_same( false, get_option( 'wp_seo_mcp_cwv_history', false ), 'W1A.34: Deletes legacy wp_seo_mcp_cwv_history option after migration' );

	// Insert an expired snapshot (120 days old) and verify run_daily_retention prunes it
	$snap_store->save(
		Snapshot_Store::TYPE_PERF_HEALTH,
		'old_target',
		[ 'score' => 50 ],
		0,
		gmdate( 'Y-m-d H:i:s', time() - ( 120 * 86400 ) ),
		false
	);
	$ret = \WP_SEO_MCP\run_daily_retention();
	test_assert_true( (int) ( $ret['pruned_snapshots'] ?? 0 ) >= 1, 'W1A.35: run_daily_retention prunes expired snapshots from wp_seo_mcp_snapshots' );

	// =========================================================================
	// 5. Tool_CWV Secret_Vault Key + 8s Timeout Budget + Snapshot_Store History
	// =========================================================================
	if ( ! function_exists( 'sodium_crypto_secretbox' ) && ! function_exists( 'openssl_encrypt' ) ) {
		if ( ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
			define( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES', 24 );
		}
		eval( '
			function sodium_crypto_secretbox( string $msg, string $nonce, string $key ): string {
				$pad = "";
				for ( $i = 0; strlen( $pad ) < strlen( $msg ); $i++ ) {
					$pad .= hash( "sha256", $key . $nonce . $i, true );
				}
				$ct  = $msg ^ substr( $pad, 0, strlen( $msg ) );
				$mac = hash_hmac( "sha256", $nonce . $ct, $key, true );
				return $mac . $ct;
			}
			function sodium_crypto_secretbox_open( string $box, string $nonce, string $key ) {
				if ( strlen( $box ) < 32 ) { return false; }
				$mac = substr( $box, 0, 32 );
				$ct  = substr( $box, 32 );
				if ( ! hash_equals( $mac, hash_hmac( "sha256", $nonce . $ct, $key, true ) ) ) { return false; }
				$pad = "";
				for ( $i = 0; strlen( $pad ) < strlen( $ct ); $i++ ) {
					$pad .= hash( "sha256", $key . $nonce . $i, true );
				}
				return $ct ^ substr( $pad, 0, strlen( $ct ) );
			}
		' );
	}
	$saved_key = Tool_CWV::save_api_key( 'AIzaSyTestVaultKey12345' );
	test_assert_true( ! is_wp_error( $saved_key ) && 'secret_vault' === ( $saved_key['source'] ?? '' ), 'W1A.36: Tool_CWV stores PSI API key encrypted in Secret_Vault' );
	test_assert_same( 'AIzaSyTestVaultKey12345', Tool_CWV::resolve_api_key(), 'W1A.37: Tool_CWV resolves decrypted PSI API key from Secret_Vault' );

	$tool_cwv = new Tool_CWV( $guard );
	$GLOBALS['wp_test_http_calls']   = [];
	$GLOBALS['wp_test_http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 8001 milliseconds' );
	$timeout_res                     = $tool_cwv->handle(
		[
			'action'        => 'get_page_vitals',
			'post_id'       => 9501,
			'strategy'      => 'mobile',
			'force_refresh' => true,
		]
	);
	test_assert_error_code( 'psi_timeout_budget', $timeout_res, 'W1A.38: Tool_CWV returns psi_timeout_budget on timeout instead of 25s stall' );
	$last_http = end( $GLOBALS['wp_test_http_calls'] );
	test_assert_true( is_array( $last_http ) && (int) ( $last_http['args']['timeout'] ?? 99 ) <= 8, 'W1A.39: Tool_CWV enforces <= 8s HTTP timeout budget' );
	test_assert_true( false !== strpos( (string) ( $last_http['url'] ?? '' ), 'key=AIzaSyTestVaultKey12345' ), 'W1A.40: Tool_CWV appends Secret_Vault PSI API key to request URL' );
	Tool_CWV::delete_api_key();

	// =========================================================================
	// 6. Safe_HTTP_Probe Explicit State Classification
	// =========================================================================
	Webhook_Dispatcher::set_dns_resolver( static fn( string $host ): array => [ '93.184.216.34' ] );
	try {
		// 6a. SSRF blocked
		$p_ssrf = Safe_HTTP_Probe::probe( 'http://127.0.0.1/secret' );
		test_assert_same( Safe_HTTP_Probe::STATE_SSRF_BLOCKED, $p_ssrf['state'], 'W1A.41: Safe_HTTP_Probe blocks localhost SSRF' );

		// 6b. Cached HIT detection
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'X-LiteSpeed-Cache' => 'hit' ],
			'body'     => '<html><body>OK</body></html>',
		];
		$p_hit = Safe_HTTP_Probe::probe( 'https://example.com/store-test-post/', [ 'same_site_only' => true ] );
		test_assert_same( Safe_HTTP_Probe::STATE_CACHED_HIT, $p_hit['state'], 'W1A.42: Safe_HTTP_Probe classifies X-LiteSpeed-Cache: hit as cached_hit' );
		test_assert_same( true, $p_hit['ok'], 'W1A.43: cached_hit sets ok=true' );

		// 6c. WAF challenge detection
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 403 ],
			'headers'  => [ 'cf-mitigated' => 'challenge' ],
			'body'     => '<html><title>Just a moment...</title></html>',
		];
		$p_waf = Safe_HTTP_Probe::probe( 'https://example.com/store-test-post/', [ 'same_site_only' => true ] );
		test_assert_same( Safe_HTTP_Probe::STATE_WAF_CHALLENGED, $p_waf['state'], 'W1A.44: Safe_HTTP_Probe classifies Cloudflare challenge as waf_challenged' );
		test_assert_same( 'cloudflare_challenge', $p_waf['waf_signature'], 'W1A.45: Identifies cloudflare_challenge signature' );

		// 6d. Same-site loopback blocked
		$GLOBALS['wp_test_http_queue'][] = new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
		$p_loop = Safe_HTTP_Probe::probe( 'https://example.com/store-test-post/', [ 'same_site_only' => true ] );
		test_assert_same( Safe_HTTP_Probe::STATE_LOOPBACK_BLOCKED, $p_loop['state'], 'W1A.46: Safe_HTTP_Probe classifies same-site cURL error as loopback_blocked' );

		// 6e. Plain 200 OK
		$GLOBALS['wp_test_http_queue'][] = [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'text/html' ],
			'body'     => '<html><body>Fresh</body></html>',
		];
		$p_ok = Safe_HTTP_Probe::probe( 'https://example.com/store-test-post/', [ 'same_site_only' => true, 'timeout' => 99 ] );
		test_assert_same( Safe_HTTP_Probe::STATE_OK, $p_ok['state'], 'W1A.47: Safe_HTTP_Probe returns ok on fresh 200 response' );
		$probe_call = end( $GLOBALS['wp_test_http_calls'] );
		test_assert_true( (int) ( $probe_call['args']['timeout'] ?? 99 ) <= Safe_HTTP_Probe::MAX_TIMEOUT_SEC, 'W1A.48: Safe_HTTP_Probe clamps excessive timeout to MAX_TIMEOUT_SEC (8s)' );
	} finally {
		Webhook_Dispatcher::set_dns_resolver( null );
	}
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v510_wave1a_debt_and_snapshots_tests();
	printf(
		"v5.1.0 Wave 1A Debt & Snapshots -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
