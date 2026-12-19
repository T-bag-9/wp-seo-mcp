<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Admin\Admin_Preview_Renderer;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\MCP\MCP_Resources;
use WP_SEO_MCP\Mutations\Media_Mutation_Handler;
use WP_SEO_MCP\Performance\Cloudflare_BYOK_Client;
use WP_SEO_MCP\Performance\Perf_Cache_Bridge;
use WP_SEO_MCP\Performance\Perf_Watchdog_Correlator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Performance_Health;

if ( ! defined( 'ABSPATH' ) ) {
	require_once __DIR__ . '/bootstrap.php';
}

function run_v550_stabilization_and_admin_sync_tests(): void {
	wp_seo_mcp_test_reset();
	\WP_SEO_MCP\activate_plugin();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	// Ensure sodium polyfill for Secret_Vault in CLI environments lacking libsodium/OpenSSL.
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
				if ( ! hash_equals( hash_hmac( "sha256", $nonce . $ct, $key, true ), $mac ) ) { return false; }
				$pad = "";
				for ( $i = 0; strlen( $pad ) < strlen( $ct ); $i++ ) {
					$pad .= hash( "sha256", $key . $nonce . $i, true );
				}
				return $ct ^ substr( $pad, 0, strlen( $ct ) );
			}
		' );
	}

	$before_pass = $GLOBALS['wp_test_stats']['passed'];
	$before_fail = $GLOBALS['wp_test_stats']['failed'];

	// 1. Version & DB Version & Tool Count Lock.
	test_assert_same( '5.5.0', WP_SEO_MCP_VERSION, 'V550.1: WP_SEO_MCP_VERSION is 5.5.0' );
	test_assert_same( '2.4.0', WP_SEO_MCP_DB_VERSION, 'V550.2: WP_SEO_MCP_DB_VERSION remains 2.4.0' );
	$readme = (string) file_get_contents( WP_SEO_MCP_DIR . 'readme.txt' );
	test_assert_true( false !== strpos( $readme, 'Stable tag: 5.5.0' ), 'V550.3: readme.txt Stable tag is 5.5.0' );

	$runtime  = \WP_SEO_MCP\boot_mcp_runtime( true );
	$all_defs = $runtime['registry']->get_definitions();
	test_assert_true( in_array( count( $all_defs ), [ 31, 33 ], true ), 'V550.4: Registered MCP tool count stays locked (31 core, +2 Woo when active, 35 total with GSC)' );

	// 2. P0 Settings save preservation (simple mode must NOT wipe v5.1-v5.5 opt-in flags).
	$settings_page_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'admin/class-settings-page.php' );
	test_assert_true( false !== strpos( $settings_page_src, 'array_merge(' ), 'V550.5: Settings save merges with $current' );
	test_assert_true( false !== strpos( $settings_page_src, "'enable_performance_module'" ), 'V550.6: Settings save preserves/saves enable_performance_module' );
	test_assert_true( false !== strpos( $settings_page_src, "'enable_zero_result_search_telemetry'" ), 'V550.7: Settings save preserves/saves enable_zero_result_search_telemetry' );
	test_assert_true( false !== strpos( $settings_page_src, "'enable_scheduled_dual_watchdog'" ), 'V550.8: Settings save preserves/saves enable_scheduled_dual_watchdog' );

	// 3. Bulk DB Cleanup fixes: orphaned_postmeta two-step, expired_transients paired deletion, post_revisions.
	$auth   = new Auth();
	$guard  = new Guard( $auth );
	$adapt  = Native_Adapter::detect_active_adapter();
	$logger = new Audit_Logger( $adapt, $auth );
	$runner = new Bulk_Job_Runner( $guard, $adapt, $logger, $auth );

	$GLOBALS['wp_test_options']['_transient_timeout_v550_stale'] = (string) ( time() - 3600 );
	$GLOBALS['wp_test_options']['_transient_v550_stale']         = 'heavy_payload_data';
	$GLOBALS['wp_test_post_meta'][999991]['_orphan_key']         = 'orphan_val';
	$GLOBALS['wp_test_posts'][88881]                             = new WP_Post(
		[
			'ID'          => 88881,
			'post_type'   => 'revision',
			'post_status' => 'inherit',
			'post_title'  => 'Old rev',
		]
	);
	$auth->set_client_context( 'test_v550', [ 'read_only', 'technical_admin' ] );
	update_option( WP_SEO_MCP_OPTION_KEY, [ 'enabled' => true, 'execution_mode' => 'live_safe', 'bound_user_id' => 1 ] );

	$job_res = $runner->create_job(
		Bulk_Job_Runner::JOB_BULK_DB_CLEANUP,
		[
			[ 'target' => 'expired_transients', 'batch_limit' => 20 ],
			[ 'target' => 'orphaned_postmeta', 'batch_limit' => 20 ],
			[ 'target' => 'post_revisions', 'batch_limit' => 20 ],
		],
		false
	);
	test_assert_true( ! is_wp_error( $job_res ), 'V550.9: bulk_db_cleanup job created' );
	$batch_id = is_array( $job_res ) ? (string) ( $job_res['batch_id'] ?? '' ) : '';
	$step_res = $runner->run_step( $batch_id, 5, 5.0 );
	test_assert_same( 'completed', (string) ( $step_res['status'] ?? '' ), 'V550.10: bulk_db_cleanup step completed' );
	test_assert_true( ! isset( $GLOBALS['wp_test_options']['_transient_timeout_v550_stale'] ), 'V550.11: Expired transient timeout deleted' );
	test_assert_true( ! isset( $GLOBALS['wp_test_options']['_transient_v550_stale'] ), 'V550.12: Paired transient value row deleted' );
	test_assert_true( ! isset( $GLOBALS['wp_test_post_meta'][999991]['_orphan_key'] ), 'V550.13: Orphaned postmeta deleted via two-step query' );
	test_assert_true( ! isset( $GLOBALS['wp_test_posts'][88881] ), 'V550.14: Post revision cleaned up' );

	// Verify no invalid MySQL DELETE ... JOIN ... LIMIT remains in bulk runner source.
	$runner_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'includes/integrations/class-bulk-job-runner.php' );
	test_assert_true( false === stripos( $runner_src, 'DELETE pm FROM' ), 'V550.15: Invalid MySQL DELETE pm FROM ... LIMIT removed' );

	// 4. Environment Fingerprint Drift + Scheduled Dual Watchdog.
	$GLOBALS['wp_test_options']['active_plugins'] = [ 'plugin-a/plugin-a.php' ];
	$GLOBALS['wp_test_options']['stylesheet']     = 'woodmart';
	$snapshots = new Snapshot_Store();
	$gsc_store = new GSC_Store();
	$perf_tool = new Tool_Performance_Health( $guard, null, null, $snapshots, $logger, $gsc_store, null );
	$perf_tool->handle( [ 'action' => 'full_summary', 'record_snapshot' => true ] );

	$GLOBALS['wp_test_options']['active_plugins'] = [ 'plugin-a/plugin-a.php', 'plugin-b/plugin-b.php' ];
	$GLOBALS['wp_test_options']['stylesheet']     = 'twentytwentyfive';
	$correlator = new Perf_Watchdog_Correlator( $logger, $snapshots, $gsc_store, null );
	$corr       = $correlator->correlate_changes( [ 'days' => 7 ] );
	test_assert_true( ! empty( $corr['env_drift']['drifted'] ), 'V550.16: Environment drift detects plugin & theme change' );
	test_assert_true( ! empty( $corr['env_drift']['changes']['plugins_activated'] ), 'V550.17: Activated plugin reported in drift' );
	test_assert_true( ! empty( $corr['env_drift']['changes']['theme_changed'] ), 'V550.18: Theme change reported in drift' );

	// Scheduled Dual Watchdog skips when disabled, cleared on deactivate/uninstall.
	$GLOBALS['wp_test_settings']['enable_scheduled_dual_watchdog'] = false;
	$wd_skip = \WP_SEO_MCP\run_scheduled_dual_watchdog();
	test_assert_same( false, $wd_skip['executed'] ?? true, 'V550.19: Scheduled watchdog skips when disabled' );
	$uninstall_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, 'wp_seo_mcp_daily_watchdog' ), 'V550.20: uninstall.php clears wp_seo_mcp_daily_watchdog' );
	$main_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'wp-seo-mcp.php' );
	test_assert_true( false !== strpos( $main_src, 'WP_SEO_MCP_WATCHDOG_CRON_HOOK' ), 'V550.21: wp-seo-mcp.php defines watchdog cron hook' );

	// 5. Media_Mutation_Handler rollback + path traversal protection.
	$tmp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wp_seo_mcp_v550_media_' . getmypid();
	@mkdir( $tmp_dir, 0777, true );
	$img_path = $tmp_dir . DIRECTORY_SEPARATOR . 'hero.jpg';
	$bak_path = $tmp_dir . DIRECTORY_SEPARATOR . 'hero.mcp-orig.jpg';
	file_put_contents( $img_path, 'RESIZED_BYTES' );
	file_put_contents( $bak_path, 'ORIGINAL_FULL_BYTES' );

	$GLOBALS['wp_test_posts'][777] = new WP_Post(
		[
			'ID'          => 777,
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'post_title'  => 'Hero Image',
		]
	);
	$GLOBALS['wp_test_attached_files'][777]                       = $img_path;
	$GLOBALS['wp_test_post_meta'][777]['_wp_attached_file']       = $img_path;
	$GLOBALS['wp_test_post_meta'][777]['_wp_attachment_metadata'] = [
		'width'    => 1920,
		'height'   => 1080,
		'filesize' => strlen( 'RESIZED_BYTES' ),
	];

	// Path traversal attempt must be rejected.
	$handler   = new Media_Mutation_Handler();
	$bad_rb    = $handler->rollback(
		777,
		'media:resize',
		(string) wp_json_encode( [ 'width' => 3000, 'height' => 2000, 'filesize' => 19 ] ),
		(string) wp_json_encode( [ 'width' => 1920, 'height' => 1080, 'filesize' => 13, 'backup_path' => __FILE__ ] ),
		true
	);
	test_assert_true( is_wp_error( $bad_rb ), 'V550.22: Media_Mutation_Handler rejects path-traversal backup_path' );

	// Valid rollback via Audit_Logger restores backup, metadata, and deletes backup.
	$log_id = $logger->record(
		'manage_bulk_operations',
		777,
		'media:resize',
		(string) wp_json_encode( [ 'width' => 3000, 'height' => 2000, 'filesize' => strlen( 'ORIGINAL_FULL_BYTES' ) ] ),
		(string) wp_json_encode( [ 'width' => 1920, 'height' => 1080, 'filesize' => strlen( 'RESIZED_BYTES' ), 'backup_path' => $bak_path ] ),
		Audit_Logger::STATUS_APPLIED
	);
	$rb_res = $logger->rollback( $log_id );
	test_assert_true( ! is_wp_error( $rb_res ), 'V550.23: Audit_Logger::rollback() succeeds for media:resize' );
	test_assert_same( 'ORIGINAL_FULL_BYTES', (string) file_get_contents( $img_path ), 'V550.24: Original file bytes restored' );
	test_assert_true( ! file_exists( $bak_path ), 'V550.25: Backup file removed after restore' );
	@unlink( $img_path );
	@rmdir( $tmp_dir );

	// 6. Batched Cloudflare URL purge in Perf_Cache_Bridge::flush_debounced_purges().
	Perf_Cache_Bridge::reset_debounced_state();
	Cloudflare_BYOK_Client::save_credentials( 'cf-test-token-123', '0123456789abcdef0123456789abcdef', true );
	$GLOBALS['wp_test_posts'][901] = new WP_Post( [ 'ID' => 901, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p901' ] );
	$GLOBALS['wp_test_posts'][902] = new WP_Post( [ 'ID' => 902, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p902' ] );
	$GLOBALS['wp_test_posts'][903] = new WP_Post( [ 'ID' => 903, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'p903' ] );

	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => '{"success":true}', 'headers' => [] ],
	];

	Perf_Cache_Bridge::queue_post_purge( 901 );
	Perf_Cache_Bridge::queue_post_purge( 902 );
	Perf_Cache_Bridge::queue_post_purge( 903 );
	$flush    = Perf_Cache_Bridge::flush_debounced_purges();
	$cf_calls = 0;
	$cf_urls  = [];
	foreach ( $GLOBALS['wp_test_http_calls'] as $hc ) {
		if ( false !== strpos( (string) ( $hc['url'] ?? '' ), 'api.cloudflare.com' ) ) {
			$cf_calls++;
			$body    = json_decode( (string) ( $hc['args']['body'] ?? '{}' ), true );
			$cf_urls = is_array( $body['files'] ?? null ) ? $body['files'] : [];
		}
	}
	test_assert_same( 1, $cf_calls, 'V550.26: flush_debounced_purges sends 1 batched Cloudflare POST for 3 posts' );
	test_assert_same( 3, count( $cf_urls ), 'V550.27: Batched Cloudflare payload includes all 3 URLs' );
	test_assert_same( 3, (int) ( $flush['cloudflare_batched_urls'] ?? 0 ), 'V550.28: Flush summary reports cloudflare_batched_urls=3' );

	// 7. Admin_Preview_Renderer structured diff tables.
	$perf_html = Admin_Preview_Renderer::render_diff(
		(string) wp_json_encode( [ 'disable_emojis' => false, 'kill_switch' => false ] ),
		(string) wp_json_encode( [ 'disable_emojis' => true, 'kill_switch' => false ] ),
		'perf:tweak'
	);
	test_assert_true( false !== strpos( $perf_html, 'wp-seo-mcp-batch-table' ) && false !== strpos( $perf_html, 'disable_emojis' ), 'V550.29: perf:tweak renders structured table' );

	$media_html = Admin_Preview_Renderer::render_diff(
		(string) wp_json_encode( [ 'width' => 3000, 'height' => 2000, 'filesize' => 512000 ] ),
		(string) wp_json_encode( [ 'width' => 1920, 'height' => 1280, 'filesize' => 180000, 'backup_path' => '/tmp/a.mcp-orig.jpg' ] ),
		'media:resize'
	);
	test_assert_true( false !== strpos( $media_html, '3000 × 2000' ) && false !== strpos( $media_html, '.mcp-orig' ), 'V550.30: media:resize renders structured table' );

	$link_html = Admin_Preview_Renderer::render_diff(
		'',
		(string) wp_json_encode( [ 'repairs' => [ [ 'surface' => 'elementor_data', 'widget_id' => 'abc123', 'old_url' => '/old', 'new_url' => '/new' ] ] ] ),
		'internal_link:rewrite'
	);
	test_assert_true( false !== strpos( $link_html, 'abc123' ) && false !== strpos( $link_html, '/new' ), 'V550.31: internal_link:rewrite renders structured table' );

	$link_href_html = Admin_Preview_Renderer::render_diff(
		'',
		(string) wp_json_encode( [ 'surface' => 'post_content', 'repairs' => [ [ 'surface' => 'post_content', 'old_href' => '/old-slug/', 'new_href' => '/new-slug/' ] ] ] ),
		'internal_link:rewrite'
	);
	test_assert_true( false !== strpos( $link_href_html, '/old-slug/' ) && false !== strpos( $link_href_html, '/new-slug/' ), 'V550.31b: internal_link:rewrite renders old_href/new_href keys' );

	// 8. MCP_Resources & Health Snapshot sync.
	$resources = new MCP_Resources( $guard, $adapt, $logger, null, new Report_Generator( $guard, $adapt, $logger ) );
	$cfg_res   = $resources->read_resource( 'wp-seo://seo/config' );
	$cfg_data  = json_decode( (string) ( $cfg_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_true( isset( $cfg_data['performance_module'] ), 'V550.32: wp-seo://seo/config exposes performance_module' );
	test_assert_true( isset( $cfg_data['byok_status']['psi_crux'] ), 'V550.33: wp-seo://seo/config exposes psi_crux status' );
	test_assert_true( isset( $cfg_data['byok_status']['cloudflare'] ), 'V550.34: wp-seo://seo/config exposes cloudflare status' );

	$hs_res  = $resources->read_resource( 'wp-seo://site/health-snapshot' );
	$hs_data = json_decode( (string) ( $hs_res['contents'][0]['text'] ?? '{}' ), true );
	test_assert_true( isset( $hs_data['performance'] ), 'V550.35: wp-seo://site/health-snapshot exposes performance block' );

	$pb_res  = $resources->read_resource( 'wp-seo://playbooks/catalog' );
	$pb_data = json_decode( (string) ( $pb_res['contents'][0]['text'] ?? '{}' ), true );
	$pb_names = array_column( (array) ( $pb_data['playbooks'] ?? [] ), 'name' );
	test_assert_true( in_array( 'performance_optimization_workflow', $pb_names, true ), 'V550.36: playbooks/catalog includes performance_optimization_workflow' );

	$prompt_names = array_column( $resources->list_prompts(), 'name' );
	test_assert_true( in_array( 'performance_optimization_workflow', $prompt_names, true ), 'V550.37: list_prompts includes performance_optimization_workflow' );
	$prompt = $resources->get_prompt( 'performance_optimization_workflow', [ 'post_id' => 901 ] );
	test_assert_true( ! is_wp_error( $prompt ), 'V550.38: get_prompt returns performance_optimization_workflow' );

	// 9. Admin view source checks (no warnings, key controls wired).
	$tab_settings = (string) file_get_contents( WP_SEO_MCP_DIR . 'admin/views/partials/tab-settings.php' );
	$tab_reports  = (string) file_get_contents( WP_SEO_MCP_DIR . 'admin/views/partials/tab-reports.php' );
	$tab_overview = (string) file_get_contents( WP_SEO_MCP_DIR . 'admin/views/partials/tab-overview.php' );
	test_assert_true( false !== strpos( $tab_settings, "'performance'" ) && false !== strpos( $tab_settings, 'wp_seo_mcp_toggle_perf_kill_switch' ), 'V550.39: tab-settings wires performance profile and Kill-Switch' );
	test_assert_true( false !== strpos( $tab_settings, 'wp_seo_mcp_save_psi_key' ) && false !== strpos( $tab_settings, 'wp_seo_mcp_save_cloudflare' ), 'V550.40: tab-settings wires PSI/CrUX and Cloudflare BYOK forms' );
	test_assert_true( false !== strpos( $tab_reports, "'seo_performance_executive'" ), 'V550.41: tab-reports wires seo_performance_executive card' );
	test_assert_true( false !== strpos( $tab_overview, 'Performance &amp; Watchdog Snapshot' ), 'V550.42: tab-overview renders Performance & Watchdog Snapshot card' );

	// 10. build-zip exclusions.
	$zip_src = (string) file_get_contents( WP_SEO_MCP_DIR . 'bin/build-zip.php' );
	test_assert_true( false !== strpos( $zip_src, 'repomix-output.xml' ), 'V550.43: build-zip excludes repomix-output.xml' );

	// 11. Unused media read-only audit (audit_assets_and_lcp action=audit_unused_media).
	$GLOBALS['wp_test_posts']     = [];
	$GLOBALS['wp_test_post_meta'] = [];
	$GLOBALS['wp_test_term_meta'] = [];

	// Create 8 image attachments: 7 used across different surfaces + 1 truly unused.
	$att_defs = [
		5101 => [ 'title' => 'Featured Img', 'file' => '2026/12/featured.webp', 'size' => 50000 ],
		5102 => [ 'title' => 'Woo Gallery Img', 'file' => '2026/12/gallery.webp', 'size' => 60000 ],
		5103 => [ 'title' => 'Elementor ID Img', 'file' => '2026/12/el-id.webp', 'size' => 70000 ],
		5104 => [ 'title' => 'Elementor URL Img', 'file' => '2026/12/el-url.webp', 'size' => 80000 ],
		5105 => [ 'title' => 'Content Block Img', 'file' => '2026/12/content-persian-عکس.webp', 'size' => 90000 ],
		5106 => [ 'title' => 'WoodMart Logo', 'file' => '2026/12/woodmart-logo.png', 'size' => 100000 ],
		5107 => [ 'title' => 'Term Thumb + OG', 'file' => '2026/12/term-og.webp', 'size' => 110000 ],
		5108 => [ 'title' => 'Orphan Unused Img', 'file' => '2026/12/orphan-unused.png', 'size' => 256000 ],
	];
	foreach ( $att_defs as $aid => $adef ) {
		$GLOBALS['wp_test_posts'][ $aid ] = new WP_Post( [
			'ID'             => $aid,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/webp',
			'post_title'     => $adef['title'],
			'post_date'      => '2026-12-18 10:00:00',
		] );
		$GLOBALS['wp_test_post_meta'][ $aid ]['_wp_attached_file']       = $adef['file'];
		$GLOBALS['wp_test_post_meta'][ $aid ]['_wp_attachment_metadata'] = [
			'file'     => $adef['file'],
			'width'    => 1200,
			'height'   => 800,
			'filesize' => $adef['size'],
		];
	}

	// Reference 5101..5107 across all WordPress/Elementor/WoodMart/Woo/SEO surfaces.
	$GLOBALS['wp_test_posts'][6001] = new WP_Post( [
		'ID'           => 6001,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '<p><img src="https://example.com/wp-content/uploads/2026/12/content-persian-%D8%B9%DA%A9%D8%B3.webp" /></p>',
	] );
	$GLOBALS['wp_test_post_meta'][6001]['_thumbnail_id']          = '5101';
	$GLOBALS['wp_test_post_meta'][6001]['_product_image_gallery'] = '5102';
	$GLOBALS['wp_test_post_meta'][6001]['_elementor_data']        = (string) wp_json_encode( [
		[
			'id'       => 'el1',
			'elType'   => 'widget',
			'settings' => [
				'image'            => [ 'id' => 5103, 'url' => 'https://example.com/wp-content/uploads/2026/12/other.webp' ],
				'background_image' => [ 'url' => 'https://example.com/wp-content/uploads/2026/12/el-url.webp' ],
			],
		],
	] );
	update_option( 'xts-woodmart-options', [ 'logo' => [ 'id' => 5106, 'url' => 'https://example.com/wp-content/uploads/2026/12/woodmart-logo.png' ] ] );
	$GLOBALS['wp_test_term_meta'][301]['thumbnail_id'] = '5107';

	$tool_lcp = new \WP_SEO_MCP\Tools\Tool_Assets_LCP( $guard );
	$unused_r = $tool_lcp->handle( [ 'action' => 'audit_unused_media', 'limit' => 20, 'page' => 1 ] );
	test_assert_true( ! is_wp_error( $unused_r ) && true === ( $unused_r['advisory_only'] ?? false ), 'V550.44: audit_unused_media returns advisory_only read-only result' );
	test_assert_same( 8, (int) ( $unused_r['scanned_attachments'] ?? 0 ), 'V550.45: audit_unused_media scanned all 8 attachments' );
	test_assert_same( 7, (int) ( $unused_r['used_count'] ?? 0 ), 'V550.46: audit_unused_media recognized all 7 referenced images across WP/Elementor/WoodMart/Woo/TermMeta' );
	test_assert_same( 1, (int) ( $unused_r['unused_count'] ?? 0 ), 'V550.47: audit_unused_media flagged only the 1 truly unused attachment' );
	test_assert_same( 5108, (int) ( $unused_r['items'][0]['attachment_id'] ?? 0 ), 'V550.48: audit_unused_media returned attachment #5108' );
	test_assert_same( 250.0, (float) ( $unused_r['reclaimable_kb'] ?? 0.0 ), 'V550.49: audit_unused_media calculated reclaimable_kb accurately' );

	printf(
		"v5.5.0 Stabilization & Admin Sync -> PASS: %d | FAIL: %d\n",
		$GLOBALS['wp_test_stats']['passed'] - $before_pass,
		$GLOBALS['wp_test_stats']['failed'] - $before_fail
	);
}

if ( basename( __FILE__ ) === basename( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) ) {
	run_v550_stabilization_and_admin_sync_tests();
	exit( $GLOBALS['wp_test_stats']['failed'] > 0 ? 1 : 0 );
}
