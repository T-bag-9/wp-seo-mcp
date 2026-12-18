<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Gutenberg_Service;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\Secret_Vault;
use WP_SEO_MCP\Tools\Tool_Audit_Posts;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_boot_contract_tests(): void {
	wp_seo_mcp_test_reset();
	$GLOBALS['wp_test_abilities'] = [];

	// Defined here (after test-site-health-mcp-v2 runs) so Abilities_Bridge live registration can be verified.
	if ( ! function_exists( 'wp_register_ability' ) ) {
		eval(
			'function wp_register_ability( string $name, array $args ): void {
				$GLOBALS["wp_test_abilities"][ $name ] = $args;
			}'
		);
	}

	// Ensure CLI test runner has an openssl_sign polyfill if PHP CLI lacks ext/openssl (runs after test-gsc-store).
	if ( ! defined( 'OPENSSL_ALGO_SHA256' ) ) {
		define( 'OPENSSL_ALGO_SHA256', 7 );
	}
	if ( ! function_exists( 'openssl_sign' ) ) {
		eval(
			'function openssl_sign( string $data, &$signature, $private_key, $algorithm = 0 ): bool {
				$signature = hash_hmac( "sha256", $data, (string) $private_key, true );
				return true;
			}'
		);
	}

	// Ensure crypto helper exists in bare PHP environments lacking both libsodium and openssl.
	$pem = '';
	if ( function_exists( 'openssl_pkey_new' ) && function_exists( 'openssl_pkey_export' ) ) {
		$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
		if ( false !== $res ) {
			@openssl_pkey_export( $res, $pem );
		} else {
			$tmp_cnf = sys_get_temp_dir() . '/wp_seo_mcp_boot_openssl.cnf';
			@file_put_contents( $tmp_cnf, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n" );
			$res = @openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $tmp_cnf ] );
			if ( false !== $res ) {
				@openssl_pkey_export( $res, $pem, null, [ 'config' => $tmp_cnf ] );
			}
			@unlink( $tmp_cnf );
		}
	}
	if ( '' === $pem ) {
		$pem = "-----BEGIN PRIVATE KEY-----\nBOOT_CONTRACT_TEST_PRIVATE_KEY\n-----END PRIVATE KEY-----\n";
	}

	// =========================================================================
	// 1. Lazy Bootstrap (0 SHOW TABLES / 0 GSC decrypt / 0 tools on frontend)
	//    + boot_mcp_runtime() Contract Validation for All Tools & Routes
	// =========================================================================
	$captured_registry = null;
	add_action(
		'wp_seo_mcp_register_tools',
		static function ( Tool_Registry $reg ) use ( &$captured_registry ): void {
			$captured_registry = $reg;
		},
		10,
		1
	);

	// Simulate fresh DB version already upgraded so frontend bootstrap() does zero SHOW TABLES.
	update_option( 'wp_seo_mcp_db_version', WP_SEO_MCP_DB_VERSION, true );
	$GLOBALS['wpdb']->queries_log = [];

	\WP_SEO_MCP\bootstrap();

	$show_tables_count = 0;
	foreach ( $GLOBALS['wpdb']->queries_log as $q ) {
		if ( false !== stripos( (string) $q, 'SHOW TABLES' ) ) {
			$show_tables_count++;
		}
	}
	test_assert_same( 0, $show_tables_count, 'Lazy bootstrap() runs 0 SHOW TABLES queries on normal frontend' );
	test_assert_true( null === $captured_registry, 'Lazy bootstrap() does NOT instantiate/register MCP tools on frontend' );
	test_assert_true( ! class_exists( 'WP_SEO_MCP\\Admin\\Admin_Preview_Renderer', false ), 'Admin_Preview_Renderer is NOT loaded in non-admin frontend mode' );

	// Now trigger boot_mcp_runtime(true) without GSC or WooCommerce configured.
	\WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $captured_registry instanceof Tool_Registry, 'boot_mcp_runtime() executes without TypeError and fires wp_seo_mcp_register_tools' );
	test_assert_true( $captured_registry->has( 'edit_gutenberg_blocks' ), 'boot_mcp_runtime() registers edit_gutenberg_blocks successfully' );
	test_assert_true( ! $captured_registry->has( 'manage_woocommerce_seo' ), 'boot_mcp_runtime() skips manage_woocommerce_seo when WooCommerce is inactive' );
	test_assert_true( ! $captured_registry->has( 'get_search_console_data' ), 'boot_mcp_runtime() skips GSC tools when GSC is not configured' );

	$base_defs = $captured_registry->get_definitions();
	test_assert_true( $captured_registry->has( 'edit_classic_html_text' ), 'boot_mcp_runtime() registers edit_classic_html_text successfully' );
	test_assert_true( $captured_registry->has( 'inspect_editable_surfaces' ), 'boot_mcp_runtime() registers inspect_editable_surfaces successfully' );
	test_assert_true( $captured_registry->has( 'edit_site_and_meta_text' ), 'boot_mcp_runtime() registers edit_site_and_meta_text successfully' );
	test_assert_true( $captured_registry->has( 'research_keywords' ), 'boot_mcp_runtime() registers research_keywords successfully' );
	test_assert_true( $captured_registry->has( 'compile_optimization_bundle' ), 'boot_mcp_runtime() registers compile_optimization_bundle successfully' );
	test_assert_same( 31, count( $base_defs ), 'boot_mcp_runtime() registers 31 core MCP tools when GSC and WooCommerce are inactive' );

	$sa_json = (string) wp_json_encode(
		[
			'type'         => 'service_account',
			'client_email' => 'boot-agent@my-project.iam.gserviceaccount.com',
			'private_key'  => $pem,
			'token_uri'    => 'https://oauth2.googleapis.com/token',
		]
	);
	$saved = GSC_Store::save_credentials( 'https://example.com', $sa_json );
	test_assert_true( is_array( $saved ) && ! empty( $saved['saved'] ), 'GSC_Store::save_credentials stores valid credentials for bootstrap GSC check' );

	// Re-run bootstrap() + rest_api_init with GSC + WooCommerce active.
	$GLOBALS['wp_test_actions']    = [];
	$GLOBALS['wp_test_abilities']  = [];
	$GLOBALS['wp_test_post_types'] = [ 'post', 'page', 'product' ];
	$captured_registry             = null;
	add_action(
		'wp_seo_mcp_register_tools',
		static function ( Tool_Registry $reg ) use ( &$captured_registry ): void {
			$captured_registry = $reg;
		},
		10,
		1
	);
	\WP_SEO_MCP\bootstrap();
	test_assert_true( null === $captured_registry, 'bootstrap() still defers tool registration even when GSC is configured' );

	$runtime = \WP_SEO_MCP\boot_mcp_runtime( true );
	test_assert_true( $captured_registry instanceof Tool_Registry, 'boot_mcp_runtime(true) succeeds when GSC is configured' );
	test_assert_true( isset( $runtime['controller'], $runtime['handler'], $runtime['resources'], $runtime['abilities_bridge'] ), 'boot_mcp_runtime() returns controller, handler, resources, and abilities_bridge' );
	test_assert_true( $captured_registry->has( 'manage_woocommerce_seo' ), 'boot_mcp_runtime() registers manage_woocommerce_seo when WooCommerce is active' );
	test_assert_true( $captured_registry->has( 'get_search_console_data' ), 'boot_mcp_runtime() registers get_search_console_data when GSC is configured' );
	test_assert_true( $captured_registry->has( 'analyze_gsc_opportunities' ), 'boot_mcp_runtime() registers analyze_gsc_opportunities when GSC is configured' );

	$all_defs     = $captured_registry->get_definitions();
	$valid_scopes = [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ];
	test_assert_same( 35, count( $all_defs ), 'boot_mcp_runtime() registers all 35 MCP tools when GSC and WooCommerce are active' );

	foreach ( $all_defs as $def ) {
		$tname = (string) ( $def['name'] ?? '' );
		test_assert_true( '' !== $tname, 'Tool contract: non-empty name' );
		test_assert_true( is_string( $def['description'] ?? null ) && '' !== trim( (string) $def['description'] ), "Tool {$tname} has non-empty description" );
		test_assert_same( 'object', $def['inputSchema']['type'] ?? '', "Tool {$tname} inputSchema.type is object" );
		test_assert_true( is_array( $def['annotations'] ?? null ) && ! empty( $def['annotations'] ), "Tool {$tname} has non-empty annotations" );
		test_assert_true( in_array( $captured_registry->get_required_scope( $tname ), $valid_scopes, true ), "Tool {$tname} has valid required_scope" );
	}

	// =========================================================================
	// 2. Abilities_Bridge & Guard::require_scope() Author vs Editor vs Admin
	// =========================================================================
	do_action( 'wp_abilities_api_init' );
	test_assert_true( isset( $GLOBALS['wp_test_abilities']['wp-seo-mcp/edit-gutenberg-blocks'] ), 'Abilities_Bridge registers edit-gutenberg-blocks' );
	test_assert_true( isset( $GLOBALS['wp_test_abilities']['wp-seo-mcp/manage-bulk-operations'] ), 'Abilities_Bridge registers manage-bulk-operations' );

	$GLOBALS['wp_test_users'][50] = (object) [
		'ID'   => 50,
		'caps' => [ 'edit_posts' => true ],
	];
	$GLOBALS['wp_test_users'][51] = (object) [
		'ID'   => 51,
		'caps' => [ 'edit_posts' => true, 'edit_others_posts' => true ],
	];
	$GLOBALS['wp_test_users'][52] = (object) [
		'ID'   => 52,
		'caps' => [ 'edit_posts' => true, 'edit_others_posts' => true, 'manage_options' => true ],
	];

	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 52,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		]
	);

	// Test Author (only edit_posts) without REST token.
	wp_set_current_user( 50 );
	$no_token_guard = new Guard( new Auth() );
	foreach ( [ 'technical_admin', 'meta_write', 'content_write', 'read_only' ] as $sc ) {
		test_assert_error_code( 'mcp_capability_denied', $no_token_guard->require_scope( $sc ), "Guard::require_scope('{$sc}') denies Author without token" );
	}

	foreach (
		[
			'wp-seo-mcp/manage-bulk-operations',
			'wp-seo-mcp/manage-404-and-redirects',
			'wp-seo-mcp/audit-site-health',
			'wp-seo-mcp/generate-seo-report',
			'wp-seo-mcp/update-seo-metadata',
			'wp-seo-mcp/edit-gutenberg-blocks',
			'wp-seo-mcp/audit-posts-seo',
			'wp-seo-mcp/get-search-console-data',
		] as $ability_id
	) {
		$perm = $GLOBALS['wp_test_abilities'][ $ability_id ]['permission_callback'] ?? null;
		test_assert_true( is_callable( $perm ) && false === call_user_func( $perm ), "Abilities_Bridge denies Author on {$ability_id}" );
	}

	$author_bulk = $captured_registry->execute( 'manage_bulk_operations', [ 'action' => 'list_jobs' ] );
	test_assert_error_code( 'mcp_capability_denied', $author_bulk, 'manage_bulk_operations blocks Author directly with mcp_capability_denied' );

	$author_sync = $captured_registry->execute( 'get_search_console_data', [ 'report_type' => 'sync_history' ] );
	test_assert_error_code( 'mcp_capability_denied', $author_sync, 'get_search_console_data(sync_history) blocks Author with mcp_capability_denied' );

	// Test Editor (edit_others_posts, no manage_options).
	wp_set_current_user( 51 );
	test_assert_true( true === $no_token_guard->require_scope( 'meta_write' ), 'Guard::require_scope(meta_write) allows Editor' );
	test_assert_true( true === $no_token_guard->require_scope( 'content_write' ), 'Guard::require_scope(content_write) allows Editor' );
	test_assert_error_code( 'mcp_capability_denied', $no_token_guard->require_scope( 'technical_admin' ), 'Guard::require_scope(technical_admin) denies Editor' );
	test_assert_true( false === call_user_func( $GLOBALS['wp_test_abilities']['wp-seo-mcp/manage-bulk-operations']['permission_callback'] ), 'Abilities_Bridge denies Editor on manage-bulk-operations' );
	test_assert_true( true === call_user_func( $GLOBALS['wp_test_abilities']['wp-seo-mcp/update-seo-metadata']['permission_callback'] ), 'Abilities_Bridge allows Editor on update-seo-metadata' );

	// Test Administrator (manage_options).
	wp_set_current_user( 52 );
	foreach ( [ 'technical_admin', 'meta_write', 'content_write', 'read_only' ] as $sc ) {
		test_assert_true( true === $no_token_guard->require_scope( $sc ), "Guard::require_scope('{$sc}') allows Administrator" );
	}
	foreach (
		[
			'wp-seo-mcp/manage-bulk-operations',
			'wp-seo-mcp/manage-404-and-redirects',
			'wp-seo-mcp/audit-site-health',
			'wp-seo-mcp/generate-seo-report',
			'wp-seo-mcp/update-seo-metadata',
			'wp-seo-mcp/edit-gutenberg-blocks',
			'wp-seo-mcp/get-search-console-data',
		] as $ability_id
	) {
		$perm = $GLOBALS['wp_test_abilities'][ $ability_id ]['permission_callback'] ?? null;
		test_assert_true( is_callable( $perm ) && true === call_user_func( $perm ), "Abilities_Bridge allows Administrator on {$ability_id}" );
	}
	$admin_bulk = $captured_registry->execute( 'manage_bulk_operations', [ 'action' => 'list_jobs' ] );
	test_assert_true( is_array( $admin_bulk ) && array_key_exists( 'jobs', $admin_bulk ), 'Administrator executes manage_bulk_operations(list_jobs) cleanly' );

	// =========================================================================
	// 3. Secret_Vault, v1.7.0 Backward Compatibility, Nonce Check & Salt Rotation
	// =========================================================================
	$vault_env = Secret_Vault::encrypt( 'vault-roundtrip-secret', 'gsc-v1' );
	test_assert_true( is_array( $vault_env ) && ! empty( $vault_env['key_fingerprint'] ), 'Secret_Vault::encrypt produces envelope with key_fingerprint' );
	test_assert_same( 'vault-roundtrip-secret', Secret_Vault::decrypt( $vault_env, 'gsc-v1' ), 'Secret_Vault::decrypt recovers plaintext' );

	// Backward compatibility with v1.7.0 envelopes lacking key_fingerprint.
	$legacy_env = $vault_env;
	unset( $legacy_env['key_fingerprint'] );
	test_assert_same( false, Secret_Vault::has_salt_mismatch( $legacy_env, 'gsc-v1' ), 'has_salt_mismatch returns false when key_fingerprint is absent (v1.7.0 compat)' );
	test_assert_same( 'vault-roundtrip-secret', Secret_Vault::decrypt( $legacy_env, 'gsc-v1' ), 'Secret_Vault::decrypt succeeds on v1.7.0 envelope without key_fingerprint' );

	// Short nonce must return WP_Error cleanly (never throw ValueError in PHP 8.2).
	$bad_nonce_env = [
		'cipher'     => 'sodium_secretbox',
		'nonce'      => base64_encode( 'short-nonce' ),
		'tag'        => '',
		'ciphertext' => base64_encode( '12345678901234567890' ),
	];
	test_assert_error_code( 'mcp_vault_corrupt_envelope', Secret_Vault::decrypt( $bad_nonce_env, 'gsc-v1' ), 'Invalid sodium nonce length returns WP_Error without throwing ValueError' );

	// Salt rotation detection.
	$status_ok = GSC_Store::get_connection_status();
	test_assert_true( ! empty( $status_ok['configured'] ) && empty( $status_ok['decryption_error'] ), 'GSC_Store::get_connection_status healthy before salt rotation' );

	$GLOBALS['wp_test_salt'] = 'rotated-wp-salt-2026';
	test_assert_error_code( 'mcp_vault_salt_changed', Secret_Vault::decrypt( $vault_env, 'gsc-v1' ), 'Secret_Vault detects salt rotation with mcp_vault_salt_changed' );
	$status_rot = GSC_Store::get_connection_status();
	test_assert_same( false, $status_rot['configured'] ?? true, 'GSC_Store::get_connection_status sets configured=false on salt rotation' );
	test_assert_same( true, $status_rot['decryption_error'] ?? false, 'GSC_Store::get_connection_status sets decryption_error=true on salt rotation' );
	test_assert_same( 'mcp_vault_salt_changed', $status_rot['error_code'] ?? '', 'GSC_Store::get_connection_status reports mcp_vault_salt_changed' );
	test_assert_same( null, GSC_Store::load_credentials(), 'GSC_Store::load_credentials returns null after salt rotation' );

	// Restore salt for GSC token tests.
	$GLOBALS['wp_test_salt'] = 'wp-seo-mcp-test-salt-default';

	// =========================================================================
	// 4. GSC token_uri SSRF Whitelist + wp_safe_remote_post + Cache Clearing
	// =========================================================================
	$evil_sa_1 = (string) wp_json_encode(
		[
			'type'         => 'service_account',
			'client_email' => 'evil@example.com',
			'private_key'  => $pem,
			'token_uri'    => 'https://evil.example/token',
		]
	);
	$evil_sa_2 = (string) wp_json_encode(
		[
			'type'         => 'service_account',
			'client_email' => 'imds@example.com',
			'private_key'  => $pem,
			'token_uri'    => 'http://169.254.169.254/token',
		]
	);
	test_assert_error_code( 'mcp_invalid_gsc_token_uri', GSC_Store::save_credentials( 'https://example.com', $evil_sa_1 ), 'Rejects non-Google token_uri https://evil.example/token' );
	test_assert_error_code( 'mcp_invalid_gsc_token_uri', GSC_Store::save_credentials( 'https://example.com', $evil_sa_2 ), 'Rejects IMDS token_uri http://169.254.169.254/token' );

	// Save valid credentials again and verify GSC_Client uses wp_safe_remote_post & caches token under exact key.
	GSC_Store::save_credentials( 'https://example.com', $sa_json );
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( [ 'access_token' => 'tok_cached_123' ] ) ],
		[ 'response' => [ 'code' => 200 ], 'body' => (string) wp_json_encode( [ 'rows' => [] ] ) ],
	];
	$gsc_client = new GSC_Client();
	$res_rows   = $gsc_client->query_search_analytics( [ 'startDate' => '2026-11-01', 'endDate' => '2026-11-07' ], false );
	test_assert_true( is_array( $res_rows ), 'GSC_Client query_search_analytics succeeds when OAuth + API mock responses are queued' );
	test_assert_same( 'POST_SAFE', $GLOBALS['wp_test_http_calls'][0]['method'] ?? '', 'GSC_Client OAuth exchange uses wp_safe_remote_post' );
	test_assert_same( true, $GLOBALS['wp_test_http_calls'][0]['args']['reject_unsafe_urls'] ?? false, 'GSC_Client OAuth exchange sets reject_unsafe_urls=true' );

	$expected_tok_key = GSC_Store::get_access_token_transient_key( 'boot-agent@my-project.iam.gserviceaccount.com', 'https://oauth2.googleapis.com/token' );
	test_assert_same( 'tok_cached_123', get_transient( $expected_tok_key ), 'GSC_Client stores token under exact wp_seo_mcp_gsc_tok_* transient key' );

	// Re-saving credentials (even with a new account) must invalidate old wp_seo_mcp_gsc_tok_* key.
	$sa_json_2 = (string) wp_json_encode(
		[
			'type'         => 'service_account',
			'client_email' => 'second-agent@my-project.iam.gserviceaccount.com',
			'private_key'  => $pem,
			'token_uri'    => 'https://oauth2.googleapis.com/token',
		]
	);
	GSC_Store::save_credentials( 'https://example.com', $sa_json_2 );
	test_assert_same( false, get_transient( $expected_tok_key ), 'save_credentials() clears previous account wp_seo_mcp_gsc_tok_* transient' );

	$second_tok_key = GSC_Store::get_access_token_transient_key( 'second-agent@my-project.iam.gserviceaccount.com', 'https://oauth2.googleapis.com/token' );
	set_transient( $second_tok_key, 'tok_second_456', 3300 );
	set_transient( 'wp_seo_mcp_gsc_access_token', 'tok_legacy', 3300 );
	GSC_Store::delete_credentials();
	test_assert_same( false, get_transient( $second_tok_key ), 'delete_credentials() clears exact wp_seo_mcp_gsc_tok_* transient' );
	test_assert_same( false, get_transient( 'wp_seo_mcp_gsc_access_token' ), 'delete_credentials() clears legacy wp_seo_mcp_gsc_access_token transient' );

	// =========================================================================
	// 5. dbDelta utf8mb4 DDL Index Safety Check
	// =========================================================================
	$GLOBALS['wpdb']->last_ddl = [];
	\WP_SEO_MCP\activate_plugin();
	test_assert_same( 6, count( $GLOBALS['wpdb']->last_ddl ), 'activate_plugin() generates 6 table DDLs' );

	foreach ( $GLOBALS['wpdb']->last_ddl as $ddl ) {
		// Map column => varchar length (if varchar).
		$varchar_lens = [];
		if ( preg_match_all( '/^\s*([a-z0-9_]+)\s+varchar\((\d+)\)/mi', $ddl, $cm, PREG_SET_ORDER ) ) {
			foreach ( $cm as $col ) {
				$varchar_lens[ strtolower( $col[1] ) ] = (int) $col[2];
			}
		}
		if ( preg_match_all( '/^\s*(?:UNIQUE\s+)?KEY\s+[a-z0-9_]+\s*\(([^)]+)\)/mi', $ddl, $km, PREG_SET_ORDER ) ) {
			foreach ( $km as $key ) {
				$parts = array_map( 'trim', explode( ',', $key[1] ) );
				foreach ( $parts as $part ) {
					if ( preg_match( '/^([a-z0-9_]+)(?:\((\d+)\))?$/i', $part, $pm ) ) {
						$col_name   = strtolower( $pm[1] );
						$prefix_len = isset( $pm[2] ) ? (int) $pm[2] : null;
						if ( isset( $varchar_lens[ $col_name ] ) && $varchar_lens[ $col_name ] > 191 ) {
							$is_safe = null !== $prefix_len && $prefix_len <= 191;
							test_assert_true( $is_safe, "utf8mb4 DDL safety: indexed varchar({$varchar_lens[$col_name]}) column '{$col_name}' uses prefix <= 191" );
						}
					}
				}
			}
		}
	}

	// =========================================================================
	// 6. dry_run = true Default Alignment (Elementor & Gutenberg sync_image_alts)
	// =========================================================================
	$GLOBALS['wp_test_posts'][601] = new WP_Post( [ 'ID' => 601, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_title' => 'Hero Image' ] );
	update_post_meta( 601, '_wp_attachment_image_alt', 'Updated Media Alt' );

	// Elementor post.
	$GLOBALS['wp_test_posts'][602] = new WP_Post( [ 'ID' => 602, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'el-default-dry', 'post_title' => 'EL Default' ] );
	$el_data_orig = wp_json_encode(
		[
			[
				'id'         => 'img_el_1',
				'elType'     => 'widget',
				'widgetType' => 'image',
				'settings'   => [
					'image' => [ 'id' => 601, 'url' => 'https://example.com/hero.jpg', 'alt' => 'Old EL Alt' ],
				],
			],
		]
	);
	update_post_meta( 602, '_elementor_data', $el_data_orig );

	// Gutenberg post.
	$GLOBALS['wp_test_posts'][603] = new WP_Post(
		[
			'ID'           => 603,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'gb-default-dry',
			'post_title'   => 'GB Default',
			'post_content' => '<!-- wp:image {"id":601} --><figure class="wp-block-image"><img src="https://example.com/hero.jpg" alt="Old GB Alt"/></figure><!-- /wp:image -->',
		]
	);

	$GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] = [];
	$el_default = $captured_registry->execute( 'edit_elementor_text', [ 'action' => 'sync_image_alts', 'post_id' => 602 ] );
	test_assert_same( 'dry_run', $el_default['status'] ?? '', 'edit_elementor_text(sync_image_alts) defaults to dry_run=true' );
	$el_map = Elementor_V2_Service::get_image_alt_map( 602 );
	test_assert_same( 'Old EL Alt', $el_map['img_el_1'] ?? '', 'edit_elementor_text(sync_image_alts) default dry_run writes 0 changes' );

	$gb_default = $captured_registry->execute( 'edit_gutenberg_blocks', [ 'action' => 'sync_image_alts', 'post_id' => 603 ] );
	test_assert_same( 'dry_run', $gb_default['status'] ?? '', 'edit_gutenberg_blocks(sync_image_alts) defaults to dry_run=true' );
	$gb_img_state = Gutenberg_Service::read_block_state( 603, '0' );
	test_assert_same( 'Old GB Alt', $gb_img_state['alt'] ?? '', 'edit_gutenberg_blocks(sync_image_alts) default dry_run writes 0 changes' );
	test_assert_same( 0, count( $GLOBALS['wpdb']->tables['wp_seo_mcp_logs'] ), 'Neither sync_image_alts default dry_run creates log rows' );

	// =========================================================================
	// 7. Non-duplication of $queue_batches & GSC decryption notice in modular admin views
	// =========================================================================
	$activity_view_src = (string) file_get_contents( dirname( __DIR__ ) . '/admin/views/partials/tab-activity.php' );
	$connect_view_src  = (string) file_get_contents( dirname( __DIR__ ) . '/admin/views/partials/tab-connect.php' );
	test_assert_same( 1, substr_count( $activity_view_src, '$queue_batches = [];' ), 'tab-activity.php defines $queue_batches only once' );
	test_assert_same( 1, substr_count( $activity_view_src, 'عملیات سریع روی دسته‌ها (Batch):' ), 'tab-activity.php renders queue batch quick-actions block only once' );

	$pending_branch_pos = strpos( $activity_view_src, "if ( 'pending' === \$activity_view )" );
	$history_branch_pos = strpos( $activity_view_src, 'تاریخچه ۵۰ تغییر اخیر' );
	$batch_pos          = strpos( $activity_view_src, '$queue_batches = [];' );
	test_assert_true(
		false !== $pending_branch_pos && false !== $history_branch_pos && false !== $batch_pos && $batch_pos > $pending_branch_pos && $batch_pos < $history_branch_pos,
		'$queue_batches block is strictly inside the pending activity branch'
	);
	test_assert_true( false !== strpos( $connect_view_src, "decryption_error" ), 'tab-connect.php renders explicit GSC salt/decryption error notice' );

	// =========================================================================
	// 8. Wave 4.2 Bugfixes: Guard Lock, UTF-8 url_path, Llms Subdir, SEOPress Schema,
	//    Tool_Audit_Posts Pagination, and content_decay URL Normalization
	// =========================================================================
	// 8a. Guard::is_post_locked() blocks MCP client even when bound_user_id === lock owner.
	wp_set_current_user( 52 );
	$GLOBALS['wp_test_post_meta'][701]['_edit_lock'] = time() . ':52';
	$mcp_auth = new Auth();
	$mcp_auth->set_client_context( 'tok_lock_test', [ 'meta_write' ] );
	$mcp_guard = new Guard( $mcp_auth );
	test_assert_true( true === $mcp_guard->is_post_locked( 701 ), 'Guard::is_post_locked() blocks authenticated MCP client even when lock owner matches bound_user_id' );

	$admin_guard = new Guard( new Auth() );
	test_assert_true( false === $admin_guard->is_post_locked( 701 ), 'Guard::is_post_locked() allows non-token same user in wp-admin' );

	// 8b. UTF-8 url_path in Content_Indexer (>300 bytes Persian slug).
	$long_persian_slug = str_repeat( 'راهنمای-جامع-سئو-', 16 ); // > 300 bytes.
	$GLOBALS['wp_test_posts'][702] = new WP_Post(
		[
			'ID'           => 702,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => $long_persian_slug,
			'post_title'   => 'تست اسلاگ طولانی فارسی',
			'post_content' => '<p>محتوای تستی برای بررسی برش ایمن UTF-8 در ایندکسر.</p>',
		]
	);
	$idx_adapter = new Native_Adapter();
	$indexer     = new Content_Indexer( $admin_guard, $idx_adapter );
	$indexer->index_post( $GLOBALS['wp_test_posts'][702], true );
	$indexed_row = $GLOBALS['wpdb']->get_row( "SELECT * FROM wp_seo_mcp_index WHERE post_id = 702", ARRAY_A );
	$stored_path = (string) ( $indexed_row['url_path'] ?? '' );
	$is_valid_utf8 = function_exists( 'mb_check_encoding' ) ? mb_check_encoding( $stored_path, 'UTF-8' ) : ( 1 === preg_match( '//u', $stored_path ) );
	test_assert_true( '' !== $stored_path && $is_valid_utf8, 'Content_Indexer stores valid UTF-8 url_path for >300 byte Persian slug' );

	// 8c. Llms_Runtime subdirectory support.
	$prev_home_url               = $GLOBALS['wp_test_home_url'];
	$GLOBALS['wp_test_home_url'] = 'https://example.com/blog';
	update_option( Tool_Site_Health::LLMS_OPTION_KEY, '# Blog LLMS' );
	$llms = new Llms_Runtime();
	$sub_res = $llms->get_virtual_response( '/blog/llms.txt' );
	test_assert_true( is_array( $sub_res ) && 200 === $sub_res['status'], 'Llms_Runtime serves /blog/llms.txt for subdirectory install' );
	test_assert_true( null === $llms->get_virtual_response( '/llms.txt' ), 'Llms_Runtime returns null for root /llms.txt on subdirectory install' );
	$GLOBALS['wp_test_home_url'] = $prev_home_url;

	// 8d. Schema_Runtime::filter_seopress_jsons() with raw JSON strings & <script> tags.
	$GLOBALS['wp_test_queried_post_id'] = 702;
	Schema_Runtime::save_overrides(
		702,
		[
			'disabled_types' => [ 'Article' ],
			'entities'       => [
				'faq_1' => [
					'@type'      => 'FAQPage',
					'mainEntity' => [ [ '@type' => 'Question', 'name' => 'Q?' ] ],
				],
			],
		]
	);
	$seopress_rt = new Schema_Runtime( 'seopress' );

	$raw_json_input = [
		'website' => (string) wp_json_encode( [ '@type' => 'WebSite', 'name' => 'Site' ] ),
		'article' => (string) wp_json_encode( [ '@type' => 'Article', 'headline' => 'Post' ] ),
	];
	$filtered_raw = $seopress_rt->filter_seopress_jsons( $raw_json_input );
	test_assert_true( isset( $filtered_raw['website'] ) && ! isset( $filtered_raw['article'] ), 'SEOPress raw JSON: preserves WebSite and removes Article' );
	test_assert_true( isset( $filtered_raw['wp_seo_mcp_faq_1'] ) && is_string( $filtered_raw['wp_seo_mcp_faq_1'] ) && false !== strpos( $filtered_raw['wp_seo_mcp_faq_1'], 'FAQPage' ), 'SEOPress raw JSON: injects FAQPage as JSON string' );

	$script_input = [
		'website' => '<script type="application/ld+json">' . wp_json_encode( [ '@type' => 'WebSite', 'name' => 'Site' ] ) . '</script>',
		'article' => '<script type="application/ld+json">' . wp_json_encode( [ '@type' => 'Article', 'headline' => 'Post' ] ) . '</script>',
	];
	$filtered_script = $seopress_rt->filter_seopress_jsons( $script_input );
	test_assert_true( isset( $filtered_script['website'] ) && ! isset( $filtered_script['article'] ), 'SEOPress <script>: preserves WebSite and removes Article' );
	test_assert_true( isset( $filtered_script['wp_seo_mcp_faq_1'] ) && 0 === strpos( $filtered_script['wp_seo_mcp_faq_1'], '<script type="application/ld+json">' ) && false !== strpos( $filtered_script['wp_seo_mcp_faq_1'], 'FAQPage' ), 'SEOPress <script>: injects FAQPage wrapped in <script type="application/ld+json">' );

	// 8e. Tool_Audit_Posts pagination with only_missing_meta = true.
	$GLOBALS['wp_test_posts'] = [];
	for ( $i = 1; $i <= 5; $i++ ) {
		$pid = 800 + $i;
		$GLOBALS['wp_test_posts'][ $pid ] = new WP_Post(
			[
				'ID'           => $pid,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => "Audit Post {$i}",
				'post_content' => '<p>Body</p>',
			]
		);
		if ( $i <= 2 ) {
			$GLOBALS['wp_test_post_meta'][ $pid ]['_wp_seo_mcp_title']       = "Title {$i}";
			$GLOBALS['wp_test_post_meta'][ $pid ]['_wp_seo_mcp_description'] = str_repeat( 'D', 80 );
		}
	}
	$audit_tool = new Tool_Audit_Posts( $admin_guard, $idx_adapter );
	$p1 = $audit_tool->handle( [ 'only_missing_meta' => true, 'per_page' => 2, 'page' => 1 ] );
	$p2 = $audit_tool->handle( [ 'only_missing_meta' => true, 'per_page' => 2, 'page' => 2 ] );
	test_assert_same( 3, $p1['pagination']['total_posts'] ?? -1, 'only_missing_meta pagination total_posts === 3' );
	test_assert_same( 2, $p1['pagination']['total_pages'] ?? -1, 'only_missing_meta pagination total_pages === 2' );
	test_assert_same( 2, count( $p1['posts'] ?? [] ), 'only_missing_meta page 1 returns 2 items' );
	test_assert_same( 1, count( $p2['posts'] ?? [] ), 'only_missing_meta page 2 returns 1 item' );

	// 8f. content_decay URL normalization (trailing slash & percent-encoding).
	$decay_gsc = new class extends GSC_Client {
		public function is_configured(): bool {
			return true;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$start = (string) ( $body['startDate'] ?? '' );
			// Earlier period has trailing slash & encoded Persian; current period has no trailing slash & decoded Persian.
			if ( strcmp( $start, gmdate( 'Y-m-d', strtotime( '-35 days' ) ) ) < 0 ) {
				return [
					[
						'keys'        => [ 'https://example.com/%D8%B3%D8%A6%D9%88/' ],
						'clicks'      => 100,
						'impressions' => 1000,
						'ctr'         => 0.1,
						'position'    => 5.0,
					],
				];
			}
			return [
				[
					'keys'        => [ 'https://example.com/سئو' ],
					'clicks'      => 95,
					'impressions' => 980,
					'ctr'         => 0.097,
					'position'    => 5.1,
				],
			];
		}
	};
	$decay_opp = new Tool_GSC_Opportunities( $decay_gsc, new Audit_Logger( $idx_adapter, new Auth() ) );
	$decay_res = $decay_opp->handle( [ 'action' => 'content_decay', 'days' => 28, 'min_prev_clicks' => 5 ] );
	test_assert_same( 0, $decay_res['count'] ?? -1, 'content_decay normalizes trailing slash and percent-encoding without false 100% drop' );
}
