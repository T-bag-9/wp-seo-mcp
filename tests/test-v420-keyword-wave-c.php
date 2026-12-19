<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Helpers\Keyword_Intelligence_Scorer;
use WP_SEO_MCP\Integrations\BYOK_Provider_Manager;
use WP_SEO_MCP\Integrations\Competitor_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\DataForSEO_Provider;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Integrations\Serper_Provider;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

function run_v420_keyword_wave_c_tests(): void {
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
		'allowed_post_types' => [ 'post', 'page', 'product' ],
	] );

	// Ensure CLI test runner has sodium polyfill if host PHP lacks libsodium/OpenSSL.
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

	// -------------------------------------------------------------------------
	// 1. Serper_Provider: Vault encryption, capability guard, SERP/PAA, 24h cache & DNS Pinning
	// -------------------------------------------------------------------------
	$serper = new Serper_Provider();
	$saved  = $serper->save_credentials( 'serper-test-secret-key-123' );
	test_assert_true( ! is_wp_error( $saved ) && true === ( $saved['configured'] ?? false ), 'WC.1: Serper_Provider saves credentials via Secret_Vault' );

	$raw_opt = get_option( Serper_Provider::OPTION_KEY, [] );
	test_assert_true( is_array( $raw_opt['envelope'] ?? null ) && ! str_contains( (string) wp_json_encode( $raw_opt ), 'serper-test-secret-key-123' ), 'WC.2: Serper API key is encrypted and never stored in plaintext' );
	test_assert_true( in_array( 'people_also_ask', $serper->get_capabilities(), true ) && in_array( 'serp', $serper->get_capabilities(), true ), 'WC.3: Serper_Provider advertises serp & people_also_ask capabilities' );

	$unsupported = $serper->get_keyword_metrics( [ 'خرید گوشی' ], 'fa', 2364 );
	test_assert_true( is_wp_error( $unsupported ) && 'mcp_byok_capability_unsupported' === $unsupported->get_error_code(), 'WC.4: Serper_Provider rejects get_keyword_metrics with mcp_byok_capability_unsupported' );

	// DNS Pinning + real HTTP mock queue for Serper.dev
	Webhook_Dispatcher::set_dns_resolver(
		static fn( string $host ): array => 'google.serper.dev' === $host ? [ '104.18.22.46' ] : [ '127.0.0.1' ]
	);
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200 ],
			'body'     => (string) wp_json_encode( [
				'organic'         => [
					[
						'position' => 1,
						'title'    => 'خرید تردمیل خانگی با قیمت مناسب',
						'link'     => 'https://www.digikala.com/search/category-treadmill/',
						'snippet'  => 'انواع تردمیل خانگی در دیجی کالا.',
					],
					[
						'position' => 2,
						'title'    => 'تجربه خرید تردمیل خانگی خوبه؟',
						'link'     => 'https://www.ninisite.com/discussion/topic/12345',
						'snippet'  => 'نظرات کاربران درباره تردمیل.',
					],
					[
						'position' => 3,
						'title'    => 'لیست قیمت تردمیل خانگی',
						'link'     => 'https://torob.com/browse/123/treadmill/',
						'snippet'  => 'مقایسه قیمت تردمیل در ترب.',
					],
				],
				'peopleAlsoAsk'   => [
					[ 'question' => 'بهترین تردمیل خانگی کدام است؟', 'snippet' => 'تردمیل با موتور DC مناسب است.' ],
					[ 'question' => 'تردمیل خانگی چند وات برق مصرف میکند؟', 'snippet' => 'بین ۵۰۰ تا ۱۵۰۰ وات.' ],
				],
				'relatedSearches' => [
					[ 'query' => 'قیمت تردمیل خانگی دیجی کالا' ],
					[ 'query' => 'تردمیل خانگی تاشو ارزان' ],
				],
			] ),
		],
	];

	$hooks_before = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	$serp_res     = $serper->get_serp_overview( 'خرید تردمیل خانگی', 'fa', 2364 );
	$hooks_after  = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	Webhook_Dispatcher::set_dns_resolver( null );

	test_assert_true( ! is_wp_error( $serp_res ) && 'serper' === ( $serp_res['provider'] ?? '' ), 'WC.5: Serper_Provider returns parsed SERP overview' );
	if ( is_wp_error( $serp_res ) ) {
		return;
	}
	test_assert_same( 'ir', $serp_res['gl'] ?? '', 'WC.6: Maps Persian/2364 to gl=ir' );
	test_assert_same( 'fa', $serp_res['hl'] ?? '', 'WC.7: Maps Persian/2364 to hl=fa' );
	test_assert_same( false, $serp_res['cached'] ?? true, 'WC.8: First Serper call is uncached' );
	test_assert_same( [ 'google.serper.dev:443:104.18.22.46' ], Webhook_Dispatcher::get_last_pinned_resolve(), 'WC.9: Serper pins google.serper.dev IP via CURLOPT_RESOLVE' );
	test_assert_same( 1, (int) ( $GLOBALS['wp_test_http_calls'][0]['http_api_curl_hooks'] ?? 0 ) - $hooks_before, 'WC.10: http_api_curl pinning hook active during Serper POST' );
	test_assert_same( $hooks_before, $hooks_after, 'WC.11: http_api_curl pinning hook cleaned up after Serper POST' );
	test_assert_true( count( (array) ( $serp_res['people_also_ask'] ?? [] ) ) === 2 && in_array( 'people_also_ask', (array) ( $serp_res['serp_features'] ?? [] ), true ), 'WC.12: Extracts people_also_ask and serp_features' );

	// 24h transient cache hit
	$serp_cached = $serper->get_serp_overview( 'خرید تردمیل خانگی', 'fa', 2364 );
	test_assert_same( true, $serp_cached['cached'] ?? false, 'WC.13: Second identical Serper query hits 24h transient cache' );

	// -------------------------------------------------------------------------
	// 2. BYOK_Provider_Manager capability routing (serp -> serper, search_volume -> dataforseo)
	// -------------------------------------------------------------------------
	$df = new DataForSEO_Provider();
	$df->save_credentials( 'df-user', 'df-pass' );

	$manager = new BYOK_Provider_Manager();
	$manager->register_provider( $serper );
	$manager->register_provider( $df );

	$serp_prov = $manager->get_provider_for_capability( 'serp' );
	$vol_prov  = $manager->get_provider_for_capability( 'search_volume' );
	test_assert_same( 'serper', null !== $serp_prov ? $serp_prov->get_provider_id() : '', 'WC.14: Capability routing picks serper for serp' );
	test_assert_same( 'dataforseo', null !== $vol_prov ? $vol_prov->get_provider_id() : '', 'WC.15: Capability routing picks dataforseo for search_volume' );

	// -------------------------------------------------------------------------
	// 3. Keyword_Intelligence_Scorer::analyze_serp_resistance()
	// -------------------------------------------------------------------------
	$empty_res = Keyword_Intelligence_Scorer::analyze_serp_resistance( 'خرید تردمیل خانگی', [] );
	test_assert_same( null, $empty_res['serp_content_resistance'], 'WC.16: analyze_serp_resistance returns null without organic_results' );

	$real_res = Keyword_Intelligence_Scorer::analyze_serp_resistance( 'خرید تردمیل خانگی', $serp_res );
	test_assert_true( is_int( $real_res['serp_content_resistance'] ) && $real_res['serp_content_resistance'] >= 0 && $real_res['serp_content_resistance'] <= 100, 'WC.17: Computes 0..100 serp_content_resistance from real SERP' );
	test_assert_same( 'ninisite.com', $real_res['ugc_weak_spots'][0]['domain'] ?? '', 'WC.18: Detects ninisite.com in ugc_weak_spots' );
	test_assert_true( count( (array) ( $real_res['marketplace_domains'] ?? [] ) ) === 2, 'WC.19: Detects digikala.com and torob.com in marketplace_domains' );

	// English UGC check (reddit.com)
	$en_res = Keyword_Intelligence_Scorer::analyze_serp_resistance( 'best wordpress seo plugin', [
		'organic_results' => [
			[ 'position' => 1, 'title' => 'Best WordPress SEO Plugin?', 'link' => 'https://www.reddit.com/r/Wordpress/comments/123' ],
			[ 'position' => 2, 'title' => 'Top SEO Tools', 'link' => 'https://example.org/seo-tools' ],
		],
	] );
	test_assert_same( 'reddit.com', $en_res['ugc_weak_spots'][0]['domain'] ?? '', 'WC.20: Detects reddit.com in ugc_weak_spots' );

	// -------------------------------------------------------------------------
	// 4. End-to-end analyze_cluster(include_serp=true) with Serper active
	// -------------------------------------------------------------------------
	$adapter       = new Native_Adapter();
	$auth          = new Auth();
	$guard         = new Guard( $auth, $adapter );
	$indexer       = new Content_Indexer( $guard, $adapter );
	$gsc           = new GSC_Store();
	$preflight     = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc );
	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$comp_engine   = new Competitor_Intelligence_Engine( $guard, $adapter, $rendered_tool );
	$kw_engine     = new Keyword_Intelligence_Engine( $gsc, $indexer, $adapter, $preflight, $comp_engine );
	$tool          = new Tool_Keyword_Research( $guard, $kw_engine, $manager );

	$cluster_res = $tool->handle( [
		'action'         => 'analyze_cluster',
		'keyword'        => 'خرید تردمیل خانگی',
		'include_depth2' => false,
		'include_serp'   => true,
	] );
	test_assert_true( ! is_wp_error( $cluster_res ), 'WC.21: analyze_cluster with active Serper succeeds' );
	test_assert_true( is_int( $cluster_res['scoring']['serp_content_resistance'] ?? null ), 'WC.22: Populates integer serp_content_resistance in analyze_cluster' );
	test_assert_same( 'high', $cluster_res['scoring']['confidence'] ?? '', 'WC.23: Upgrades confidence to high when live SERP is analyzed' );
	test_assert_true( in_array( 'بهترین تردمیل خانگی کدام است؟', (array) ( $cluster_res['discovery']['questions'] ?? [] ), true ), 'WC.24: Merges Serper PAA questions into discovery.questions' );
	test_assert_same( 'serper', $cluster_res['serp_analysis']['provider'] ?? '', 'WC.25: Populates serp_analysis with provider=serper and SERP signals' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v420_keyword_wave_c_tests();
	printf(
		"Wave C Keyword Intelligence -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
