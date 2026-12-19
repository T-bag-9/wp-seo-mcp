<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Admin\Settings_Page;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Serper_Provider;
use WP_SEO_MCP\Security\Audit_Logger;

function run_v420_keyword_wave_d_tests(): void {
	wp_seo_mcp_test_reset();

	if ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) ) {
		define( 'WP_SEO_MCP_TEST_MODE', true );
	}
	if ( ! function_exists( 'admin_url' ) ) {
		function admin_url( string $path = '' ): string {
			return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
		}
	}
	if ( ! function_exists( 'wp_nonce_field' ) ) {
		function wp_nonce_field( string $action = '', string $name = '_wpnonce', bool $referer = true, bool $echo = true ): string {
			$out = '<input type="hidden" name="' . $name . '" value="test-nonce" />';
			if ( $echo ) {
				echo $out;
			}
			return $out;
		}
	}
	if ( ! function_exists( 'selected' ) ) {
		function selected( $selected, $current = true, bool $echo = true ): string {
			$res = (string) $selected === (string) $current ? ' selected="selected"' : '';
			if ( $echo ) {
				echo $res;
			}
			return $res;
		}
	}
	if ( ! function_exists( 'check_admin_referer' ) ) {
		function check_admin_referer( string $action = '-1', string $query_arg = '_wpnonce' ): bool {
			return true;
		}
	}
	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( $key, $value = '', $url = '' ): string {
			if ( is_array( $key ) ) {
				$url = (string) $value;
				$qs  = http_build_query( $key );
			} else {
				$url = (string) $url;
				$qs  = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
			}
			return $url . ( '' !== $qs ? ( false !== strpos( $url, '?' ) ? '&' : '?' ) . $qs : '' );
		}
	}
	if ( ! function_exists( 'wp_create_nonce' ) ) {
		function wp_create_nonce( string $action = '-1' ): string {
			return 'test-nonce-' . $action;
		}
	}
	if ( ! function_exists( 'wp_safe_redirect' ) ) {
		function wp_safe_redirect( string $location, int $status = 302 ): bool {
			$GLOBALS['wp_test_last_redirect'] = $location;
			return true;
		}
	}

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'          => true,
		'bound_user_id'    => 1,
		'execution_mode'   => 'live_safe',
		'wizard_completed' => true,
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

	$adapter = new Native_Adapter();
	$logger  = new Audit_Logger( $adapter );
	$page    = new Settings_Page( $logger, $adapter );
	$page->register();

	// Seed GSC data so mine_gsc_gaps & quick_wins populate the workspace table.
	$gsc = new GSC_Store();
	global $wpdb;
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => gmdate( 'Y-m-d', time() - 86400 ),
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'post_id'        => 8101,
		'page_url'       => 'https://example.com/treadmill-guide/',
		'query_text'     => 'خرید تردمیل خانگی',
		'clicks'         => 5,
		'impressions'    => 950,
		'ctr'            => 0.0052,
		'position'       => 12.0,
	] );
	$wpdb->insert( $gsc->get_table_name(), [
		'metric_date'    => gmdate( 'Y-m-d', time() - 86400 ),
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'post_id'        => 8102,
		'page_url'       => 'https://example.com/what-is-seo/',
		'query_text'     => 'سئو چیست',
		'clicks'         => 40,
		'impressions'    => 1500,
		'ctr'            => 0.026,
		'position'       => 8.0,
	] );

	// 1. Overview header includes Keywords Workspace tab link
	$_GET = [ 'tab' => 'overview' ];
	ob_start();
	$page->render_page();
	$overview_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $overview_html, 'tab=keywords' ) && false !== strpos( $overview_html, 'تحقیق کلمات کلیدی' ), 'WD.1: Navigation includes Keyword Research Workspace tab' );

	// 2. Render Keywords tab (mine_gsc_gaps)
	$_GET = [ 'tab' => 'keywords', 'kw_mode' => 'mine_gsc_gaps' ];
	ob_start();
	$page->render_page();
	$kw_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $kw_html, 'میز کار تحقیق کلمات کلیدی' ), 'WD.2: Keywords tab renders workspace heading' );
	test_assert_true( false !== strpos( $kw_html, 'خرید تردمیل خانگی' ) && false !== strpos( $kw_html, 'سئو چیست' ), 'WD.3: Workspace table lists GSC clusters' );
	test_assert_true( false !== strpos( $kw_html, 'حلقه بازخورد ۳۰ روزه' ), 'WD.4: Renders 30-day Measure Batch Impact section' );
	test_assert_true( false !== strpos( $kw_html, 'Serper.dev' ) && false !== strpos( $kw_html, 'DataForSEO' ), 'WD.5: Renders Serper.dev and DataForSEO BYOK forms' );

	// 3. Filter by Funnel (bofu) -> excludes TOFU query 'سئو چیست'
	$_GET = [ 'tab' => 'keywords', 'kw_mode' => 'mine_gsc_gaps', 'kw_funnel' => 'bofu' ];
	ob_start();
	$page->render_page();
	$filtered_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $filtered_html, 'خرید تردمیل خانگی' ) && false === strpos( $filtered_html, 'سئو چیست' ), 'WD.6: Funnel filter (bofu) filters cluster table accurately' );

	// 4. CSV Export (with UTF-8 BOM & Formula Injection protection) & JSON Export
	$_REQUEST = [
		'action'    => 'wp_seo_mcp_export_keywords',
		'format'    => 'csv',
		'kw_mode'   => 'mine_gsc_gaps',
		'kw_funnel' => 'bofu',
		'_wpnonce'  => wp_create_nonce( 'wp_seo_mcp_export_keywords' ),
	];
	ob_start();
	$page->handle_export_keywords();
	$csv_out = (string) ob_get_clean();
	test_assert_true( str_starts_with( $csv_out, "\xEF\xBB\xBFKeyword,Intent,Funnel" ), 'WD.7: CSV export includes UTF-8 BOM and headers' );
	test_assert_true( false !== strpos( $csv_out, 'خرید تردمیل خانگی' ) && false === strpos( $csv_out, 'سئو چیست' ), 'WD.8: CSV export respects active filters' );

	$_REQUEST['format'] = 'json';
	ob_start();
	$page->handle_export_keywords();
	$json_out = json_decode( (string) ob_get_clean(), true );
	test_assert_true( is_array( $json_out ) && 1 === (int) ( $json_out['total'] ?? 0 ) && 'خرید تردمیل خانگی' === ( $json_out['rows'][0]['keyword'] ?? '' ), 'WD.9: JSON export returns structured filtered rows' );

	// 5. Save & Delete Serper API Key via Settings_Page admin-post handlers
	$_POST = [
		'serper_api_key'   => 'serper-admin-ui-secret-999',
		'serper_daily_cap' => '250',
		'_wpnonce'         => wp_create_nonce( 'wp_seo_mcp_save_serper' ),
	];
	$GLOBALS['wp_test_last_redirect'] = '';
	$page->handle_save_serper();
	$serper_opt = get_option( Serper_Provider::OPTION_KEY, [] );
	test_assert_true( is_array( $serper_opt['envelope'] ?? null ) && 250 === (int) ( $serper_opt['daily_cap'] ?? 0 ), 'WD.10: handle_save_serper encrypts key and stores daily_cap' );
	test_assert_true( false !== strpos( (string) ( $GLOBALS['wp_test_last_redirect'] ?? '' ), 'serper_saved' ), 'WD.11: handle_save_serper redirects with serper_saved notice' );

	$_POST = [ '_wpnonce' => wp_create_nonce( 'wp_seo_mcp_delete_serper' ) ];
	$page->handle_delete_serper();
	test_assert_same( [], get_option( Serper_Provider::OPTION_KEY, [] ), 'WD.12: handle_delete_serper removes stored Serper credentials' );

	// 6. 30-day Measure Batch Impact integration in workspace
	$log_id = $logger->record(
		'update_meta',
		8101,
		'title',
		'Old Title',
		'خرید تردمیل خانگی - راهنمای جامع',
		Audit_Logger::STATUS_APPLIED,
		[ 'batch_id' => 'batch_wave_d_test' ]
	);
	test_assert_true( $log_id > 0, 'WD.13: Applied batch log created for impact feedback test' );

	$_GET = [
		'tab'             => 'keywords',
		'kw_mode'         => 'mine_gsc_gaps',
		'impact_batch_id' => 'batch_wave_d_test',
		'impact_days'     => '30',
	];
	ob_start();
	$page->render_page();
	$impact_html = (string) ob_get_clean();
	test_assert_true( false !== strpos( $impact_html, 'batch_wave_d_test' ) && false !== strpos( $impact_html, 'نتیجه سنجش دسته' ), 'WD.14: Renders measure_batch_impact report inside workspace' );
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	require_once __DIR__ . '/bootstrap.php';
	run_v420_keyword_wave_d_tests();
	printf(
		"Wave D Keyword Workspace -> PASS: %d | FAIL: %d\n",
		(int) ( $GLOBALS['wp_test_stats']['passed'] ?? 0 ),
		(int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 )
	);
	exit( (int) ( $GLOBALS['wp_test_stats']['failed'] ?? 0 ) > 0 ? 1 : 0 );
}
