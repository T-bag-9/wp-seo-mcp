<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_GSC;

function run_gsc_store_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'             => true,
			'bound_user_id'       => 1,
			'execution_mode'      => 'live_safe',
			'allowed_post_types'  => [ 'post', 'page' ],
			'allow_private_posts' => false,
		]
	);

	// Generate an ephemeral RSA key in memory (providing a minimal config for Windows PHP if needed).
	$pem = '';
	if ( function_exists( 'openssl_pkey_new' ) && function_exists( 'openssl_pkey_export' ) ) {
		$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
		if ( false !== $res ) {
			@openssl_pkey_export( $res, $pem );
		} else {
			$tmp_cnf = sys_get_temp_dir() . '/wp_seo_mcp_test_openssl.cnf';
			@file_put_contents( $tmp_cnf, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n" );
			$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $tmp_cnf ] );
			if ( false !== $res ) {
				@openssl_pkey_export( $res, $pem, null, [ 'config' => $tmp_cnf ] );
			}
			@unlink( $tmp_cnf );
		}
	}
	if ( '' === $pem ) {
		$pem = "-----BEGIN PRIVATE KEY-----\nTEST_KEY_MATERIAL_FOR_CLI_UNIT_TEST\n-----END PRIVATE KEY-----\n";
	}

	$sa_json = (string) wp_json_encode(
		[
			'type'         => 'service_account',
			'client_email' => 'seo-agent@my-project.iam.gserviceaccount.com',
			'private_key'  => $pem,
			'token_uri'    => 'https://oauth2.googleapis.com/token',
		]
	);

	// If host PHP CLI lacks both libsodium and OpenSSL, verify clean mcp_no_crypto_extension error first,
	// then provide a CLI-only sodium_crypto_secretbox polyfill so the full round-trip can be tested.
	if ( ! function_exists( 'sodium_crypto_secretbox' ) && ! function_exists( 'openssl_encrypt' ) ) {
		test_assert_error_code( 'mcp_no_crypto_extension', GSC_Store::save_credentials( 'https://example.com', $sa_json ), 'Returns mcp_no_crypto_extension when no crypto extension is loaded' );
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

	// 1. Encrypted save -> masked status -> decrypted load -> delete.
	$saved = GSC_Store::save_credentials( 'https://example.com', $sa_json );
	test_assert_true( is_array( $saved ) && ! empty( $saved['saved'] ), 'save_credentials succeeds' );
	test_assert_same( 'https://example.com/', is_array( $saved ) ? ( $saved['site_url'] ?? '' ) : '', 'sanitize_gsc_property adds trailing slash' );
	test_assert_same( 'seo-***@my-project.iam.gserviceaccount.com', is_array( $saved ) ? ( $saved['client_email'] ?? '' ) : '', 'save_credentials masks client_email' );

	$raw_opt = get_option( GSC_Store::CONFIG_OPTION_KEY, [] );
	$opt_str = (string) wp_json_encode( $raw_opt );
	test_assert_true( false === strpos( $opt_str, 'BEGIN PRIVATE KEY' ) && ! isset( $raw_opt['private_key'] ), 'Raw private_key is never stored in wp_options' );

	$status = GSC_Store::get_connection_status();
	test_assert_true( ! empty( $status['configured'] ), 'get_connection_status reports configured=true' );
	test_assert_same( 'seo-***@my-project.iam.gserviceaccount.com', $status['client_email'] ?? '', 'get_connection_status masks client_email' );
	test_assert_true( ! isset( $status['private_key'] ) && ! isset( $status['ciphertext'] ), 'get_connection_status never exposes private_key or ciphertext' );

	$loaded = GSC_Store::load_credentials();
	test_assert_true( is_array( $loaded ), 'load_credentials decrypts stored credentials' );
	test_assert_same( $pem, $loaded['private_key'] ?? '', 'load_credentials recovers exact private_key' );

	// 2. Validation errors (invalid JSON, non-service_account, invalid sc-domain, invalid calendar date).
	test_assert_error_code( 'mcp_invalid_gsc_json', GSC_Store::save_credentials( 'https://example.com/', '{bad' ), 'Rejects malformed JSON' );
	test_assert_error_code( 'mcp_invalid_gsc_account_type', GSC_Store::save_credentials( 'https://example.com/', wp_json_encode( [ 'type' => 'authorized_user' ] ) ), 'Rejects non-service_account type' );
	test_assert_error_code( 'mcp_invalid_gsc_property', GSC_Store::save_credentials( 'sc-domain:invalid_domain', $sa_json ), 'Rejects invalid sc-domain format' );

	$store = new GSC_Store();
	$mock_client = new class extends GSC_Client {
		public array $batches = [];
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$sr = (int) ( $body['startRow'] ?? 0 );
			return $this->batches[ $sr ] ?? [];
		}
	};

	test_assert_error_code( 'mcp_invalid_date_range', $store->sync_date_range( $mock_client, '2026-02-30', '2026-03-01' ), 'Rejects impossible calendar date 2026-02-30 via checkdate()' );

	// 3. sync_date_range: insert, upsert without duplicates, pagination has_more/next_start_row, post_id mapping.
	$GLOBALS['wp_test_posts'][901] = new WP_Post( [ 'ID' => 901, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'seo-guide', 'post_title' => 'SEO Guide' ] );
	$GLOBALS['wp_test_posts'][902] = new WP_Post( [ 'ID' => 902, 'post_type' => 'post', 'post_status' => 'private', 'post_name' => 'secret-draft', 'post_title' => 'Secret' ] );

	$mock_client->batches[0] = [
		[ 'keys' => [ '2026-11-01', 'https://example.com/seo-guide/', 'seo guide' ], 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.10, 'position' => 4.0 ],
		[ 'keys' => [ '2026-11-02', 'https://example.com/seo-guide/', 'seo guide' ], 'clicks' => 20, 'impressions' => 300, 'ctr' => 0.066667, 'position' => 8.0 ],
	];

	$sync1 = $store->sync_date_range( $mock_client, '2026-11-01', '2026-11-10', 'page_query', 2, 0 );
	test_assert_same( 2, $sync1['rows_inserted'] ?? 0, 'Initial sync inserts 2 rows' );
	test_assert_same( true, $sync1['has_more'] ?? false, 'has_more=true when rows_fetched == row_limit' );
	test_assert_same( 2, $sync1['next_start_row'] ?? -1, 'next_start_row=2' );

	// Upsert same rows again -> 0 inserted, 2 updated.
	$sync_upsert = $store->sync_date_range( $mock_client, '2026-11-01', '2026-11-10', 'page_query', 5, 0 );
	test_assert_same( 0, $sync_upsert['rows_inserted'] ?? -1, 'Re-sync inserts 0 duplicate rows' );
	test_assert_same( 2, $sync_upsert['rows_updated'] ?? -1, 'Re-sync updates 2 existing rows' );
	test_assert_same( false, $sync_upsert['has_more'] ?? true, 'has_more=false when rows_fetched < row_limit' );
	test_assert_true( array_key_exists( 'next_start_row', $sync_upsert ) && null === $sync_upsert['next_start_row'], 'next_start_row=null on last page' );

	// 4. query_metrics aggregation (weighted position: (4*100 + 8*300)/400 = 7.0) + post_id filter + prune_old_metrics.
	$agg = $store->query_metrics( [ 'dimension_type' => 'page_query', 'start_date' => '2026-11-01', 'end_date' => '2026-11-10', 'post_id' => 901 ] );
	test_assert_same( 1, count( $agg ), 'query_metrics aggregates 2 dates into 1 row' );
	test_assert_same( 30, $agg[0]['clicks'] ?? 0, 'Aggregated clicks = 30' );
	test_assert_same( 400, $agg[0]['impressions'] ?? 0, 'Aggregated impressions = 400' );
	test_assert_same( 7.0, $agg[0]['position'] ?? 0.0, 'Impression-weighted average position = 7.0' );

	// Seed an old row from 2020-01-01 and prune_old_metrics(180).
	$GLOBALS['wpdb']->insert(
		$store->get_table_name(),
		[
			'metric_date'    => '2020-01-01',
			'dimension_type' => 'page',
			'url_hash'       => md5( '/old' ),
			'page_url'       => 'https://example.com/old/',
			'post_id'        => 0,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 1,
			'impressions'    => 10,
			'ctr'            => 0.1,
			'position'       => 5.0,
			'synced_at'      => '2020-01-01 00:00:00',
		]
	);
	$pruned = $store->prune_old_metrics( 180 );
	test_assert_same( 1, $pruned, 'prune_old_metrics removes 1 row older than 180 days' );

	// 5. Tool_GSC: sync_status, stored_metrics (blocks private post 902), sync_history (blocks read_only token, allows technical_admin).
	$auth = new Auth();
	$auth->set_client_context( 'tok_ro', [ 'read_only' ] );
	$guard = new Guard( $auth );
	$tool  = new Tool_GSC( $mock_client, $guard, $store );

	$st_res = $tool->handle( [ 'report_type' => 'sync_status' ] );
	test_assert_same( 2, $st_res['total_rows'] ?? 0, 'Tool_GSC sync_status returns total_rows=2' );

	$priv_err = $tool->handle( [ 'report_type' => 'stored_metrics', 'post_id' => 902 ] );
	test_assert_error_code( 'mcp_private_post_forbidden', $priv_err, 'Tool_GSC stored_metrics blocks private post_id when allow_private_posts=false' );

	$ro_sync = $tool->handle( [ 'report_type' => 'sync_history', 'start_date' => '2026-11-01', 'end_date' => '2026-11-10' ] );
	test_assert_error_code( 'mcp_insufficient_scope', $ro_sync, 'Tool_GSC sync_history blocks read_only token' );

	$auth->set_client_context( 'tok_admin', [ 'read_only', 'technical_admin' ] );
	$admin_sync = $tool->handle( [ 'report_type' => 'sync_history', 'start_date' => '2026-11-01', 'end_date' => '2026-11-10' ] );
	test_assert_same( 2, $admin_sync['rows_updated'] ?? 0, 'Tool_GSC sync_history succeeds with technical_admin scope' );

	// Clean up credentials.
	GSC_Store::delete_credentials();
	test_assert_same( false, GSC_Store::get_connection_status()['configured'], 'delete_credentials clears encrypted GSC config' );
}
