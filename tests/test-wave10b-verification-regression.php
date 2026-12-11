<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\AIOSEO_Adapter;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEOPress_Adapter;
use WP_SEO_MCP\Adapters\Yoast_Adapter;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Media_Alt;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;
use WP_SEO_MCP\Tools\Tool_SEO_Controls;
use WP_SEO_MCP\Tools\Tool_Site_Health;
use WP_SEO_MCP\Tools\Tool_Update_Meta;

function run_wave10b_verification_regression_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_is_ssl']          = true;
	$GLOBALS['wp_test_home_url']        = 'https://example.com';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [
			'manage_options'    => true,
			'manage_categories' => true,
			'edit_others_posts' => true,
			'edit_posts'        => true,
			'edit_post'         => true,
		],
	];

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'             => true,
			'bound_user_id'       => 1,
			'execution_mode'      => 'live_safe',
			'allowed_post_types'  => [ 'post', 'page' ],
			'allow_private_posts' => false,
		],
		false
	);

	$adapter = new RankMath_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_10b', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard  = new Guard( $auth );
	$logger = new Audit_Logger( $adapter, $auth );

	$GLOBALS['wp_test_posts'][10201] = new WP_Post(
		[
			'ID'                => 10201,
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_title'        => 'دوره زبان انگلیسی کلام',
			'post_name'         => 'english-course',
			'post_content'      => '<p>محتوای صفحه</p>',
			'post_modified_gmt' => '2026-12-10 10:00:00',
		]
	);
	$GLOBALS['wp_test_posts'][10202] = new WP_Post(
		[
			'ID'             => 10202,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/webp',
			'post_title'     => 'Kalam Class Photo',
			'post_parent'    => 10201,
		]
	);
	$GLOBALS['wp_test_terms'][10250] = (object) [
		'term_id'     => 10250,
		'taxonomy'    => 'category',
		'name'        => 'دوره‌ها',
		'slug'        => 'courses',
		'description' => '',
	];

	// =========================================================================
	// 1. Read-After-Write Verification (live_safe + apply_staged + strict mismatch)
	// =========================================================================
	$meta_tool = new Tool_Update_Meta( $guard, $adapter, $logger );
	$meta_res  = $meta_tool->handle(
		[
			'post_id'     => 10201,
			'title'       => 'دوره زبان انگلیسی کلام | مشگین‌شهر',
			'description' => 'دوره‌های مکالمه زبان انگلیسی در آموزشگاه کلام با تعیین سطح رایگان.',
			'canonical'   => 'https://example.com/english-course/',
		]
	);
	test_assert_true( is_array( $meta_res ) && ! is_wp_error( $meta_res ), '10B.1: Tool_Update_Meta live_safe write succeeds' );
	test_assert_same( true, $meta_res['changes'][0]['verification']['verified'] ?? false, '10B.2: Tool_Update_Meta attaches Read-After-Write verified=true for title' );
	test_assert_same( 'verified', $meta_res['changes'][0]['verification']['status'] ?? '', '10B.3: Verification status is verified' );

	$alt_tool = new Tool_Media_Alt( $guard, $logger );
	$alt_res  = $alt_tool->handle_update( [ 'attachment_id' => 10202, 'alt_text' => 'کلاس زبان انگلیسی کلام' ] );
	test_assert_same( true, $alt_res['verification']['verified'] ?? false, '10B.4: Tool_Media_Alt attaches Read-After-Write verified=true' );

	$ctrl_tool = new Tool_SEO_Controls( $guard, $logger );
	$soc_res   = $ctrl_tool->handle(
		[
			'action'         => 'set_social',
			'post_id'        => 10201,
			'og_title'       => 'کلاس مکالمه انگلیسی کلام',
			'og_description' => 'دوره‌های تخصصی مکالمه برای کودکان، نوجوانان و بزرگسالان.',
		]
	);
	test_assert_same( true, $soc_res['verification']['verified'] ?? false, '10B.5: Tool_SEO_Controls set_social verifies written social metadata' );

	$thumb_res = $ctrl_tool->handle( [ 'action' => 'set_featured_image', 'post_id' => 10201, 'attachment_id' => 10202 ] );
	test_assert_same( true, $thumb_res['verification']['verified'] ?? false, '10B.6: Tool_SEO_Controls set_featured_image verifies written _thumbnail_id' );

	$term_res = $ctrl_tool->handle(
		[
			'action'    => 'set_taxonomy_seo',
			'term_id'   => 10250,
			'taxonomy'  => 'category',
			'seo_title' => 'دوره‌های زبان انگلیسی | کلام',
		]
	);
	test_assert_same( true, $term_res['verification']['verified'] ?? false, '10B.7: Tool_SEO_Controls set_taxonomy_seo verifies written term SEO' );

	// Staged apply_staged verification (control:robots + site:llms_txt)
	$robots_staged = $ctrl_tool->handle( [ 'action' => 'set_robots', 'post_id' => 10201, 'directives' => [ 'noindex', 'follow' ] ] );
	$robots_log_id = (int) ( $robots_staged['log_id'] ?? 0 );
	test_assert_true( true === $logger->apply_staged( $robots_log_id ), '10B.8: apply_staged succeeds for control:robots' );
	test_assert_same( 'verified', $logger->get_last_verification()['status'] ?? '', '10B.9: apply_staged records Read-After-Write verified status for robots' );

	// Simulated silent write mutation / corruption adapter (returns true on write, but DB holds truncated value)
	$corrupt_adapter = new class extends Native_Adapter {
		public function update_field( int $post_id, string $field, string $value ): bool {
			return parent::update_field( $post_id, $field, 'CORRUPTED_BY_CACHE_OR_HOOK' );
		}
	};
	$corrupt_logger    = new Audit_Logger( $corrupt_adapter, $auth );
	$corrupt_meta_tool = new Tool_Update_Meta( $guard, $corrupt_adapter, $corrupt_logger );
	$corrupt_res       = $corrupt_meta_tool->handle( [ 'post_id' => 10201, 'title' => 'Expected Clean Title' ] );
	test_assert_same( false, $corrupt_res['changes'][0]['verification']['verified'] ?? true, '10B.10: Read-After-Write detects silent corruption on live write' );
	test_assert_same( 'mismatch', $corrupt_res['changes'][0]['verification']['status'] ?? '', '10B.11: Verification status reports mismatch on silent overwrite' );
	test_assert_same( 'CORRUPTED_BY_CACHE_OR_HOOK', $corrupt_res['changes'][0]['verification']['actual'] ?? '', '10B.12: Verification reports actual persisted value' );

	// Strict verify mode on apply_staged aborts on mismatch and marks apply_mismatch (never silently resets to pending)
	$pending_corrupt_id = $corrupt_logger->record( 'update_seo_metadata', 10201, 'seo:description', '', 'Expected Meta Description', Audit_Logger::STATUS_PENDING );
	$strict_err         = $corrupt_logger->apply_staged( $pending_corrupt_id, true );
	test_assert_error_code( 'mcp_write_verification_failed', $strict_err, '10B.13: apply_staged(strict_verify=true) returns mcp_write_verification_failed on mismatch' );
	test_assert_same( Audit_Logger::STATUS_APPLY_MISMATCH, $corrupt_logger->get_log( $pending_corrupt_id )['status'] ?? '', '10B.14: Failed strict verification persists apply_mismatch for human review' );

	// Bulk staged apply collects verification_warnings_count
	$pending_bulk_id = $corrupt_logger->record( 'update_seo_metadata', 10201, 'seo:focus_keyword', '', 'کلاس زبان', Audit_Logger::STATUS_PENDING );
	$bulk_apply_res  = $corrupt_logger->bulk_apply_staged( [ $pending_bulk_id ] );
	test_assert_same( 1, (int) ( $bulk_apply_res['verification_warnings_count'] ?? 0 ), '10B.15: bulk_apply_staged reports verification_warnings_count when Read-After-Write mismatches' );

	// =========================================================================
	// 2. Stored vs Rendered Drift Audit (in_sync, template vars, multi-field drift, duplicate JSON-LD)
	// =========================================================================
	// Put clean Schema_Runtime overrides on 10201: Course enabled + Article disabled
	Schema_Runtime::save_overrides(
		10201,
		[
			'disabled_types' => [ 'Article' ],
			'disabled_ids'   => [],
			'entities'       => [
				'course_main' => [
					'@type'       => 'Course',
					'name'        => 'دوره زبان انگلیسی',
					'description' => 'دوره مکالمه',
				],
			],
		]
	);

	// 2a. Perfectly in-sync live HTML (note: robots on 10201 is currently noindex, follow)
	$in_sync_html = '<!DOCTYPE html><html><head>'
		. '<title>دوره زبان انگلیسی کلام | مشگین‌شهر</title>'
		. '<meta name="description" content="دوره‌های مکالمه زبان انگلیسی در آموزشگاه کلام با تعیین سطح رایگان." />'
		. '<meta name="robots" content="noindex, follow" />'
		. '<link rel="canonical" href="https://example.com/english-course/" />'
		. '<meta property="og:title" content="کلاس مکالمه انگلیسی کلام" />'
		. '<meta property="og:description" content="دوره‌های تخصصی مکالمه برای کودکان، نوجوانان و بزرگسالان." />'
		. '<script type="application/ld+json">{"@graph":[{"@type":"WebPage","@id":"https://example.com/english-course/#webpage"},{"@type":"Course","name":"دوره زبان انگلیسی"}]}</script>'
		. '</head><body><main><h1>دوره زبان انگلیسی کلام</h1><p>متن نمونه</p></main></body></html>';

	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => $in_sync_html,
	];

	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$sync_audit    = $rendered_tool->handle( [ 'action' => 'audit_stored_vs_rendered', 'post_id' => 10201, 'force_refresh' => true ] );
	test_assert_true( is_array( $sync_audit ) && ! is_wp_error( $sync_audit ), '10B.16: audit_stored_vs_rendered succeeds on in-sync page' );
	test_assert_same( true, $sync_audit['in_sync'] ?? false, '10B.17: In-sync page reports in_sync=true' );
	test_assert_same( 0, (int) ( $sync_audit['drift_count'] ?? -1 ), '10B.18: In-sync page reports 0 drifts' );

	// 2b. Drifted live HTML (stale cache: wrong title, empty meta desc, wrong canonical, index instead of noindex, Article still present & duplicated, Course missing)
	$drifted_html = '<!DOCTYPE html><html><head>'
		. '<title>عنوان قدیمی کش‌شده</title>'
		. '<meta name="description" content="" />'
		. '<meta name="robots" content="index, follow" />'
		. '<link rel="canonical" href="https://example.com/other-url/" />'
		. '<meta property="og:title" content="عنوان OG قدیمی" />'
		. '<script type="application/ld+json">{"@graph":[{"@type":"Article","headline":"A1"},{"@type":"Article","headline":"A2"}]}</script>'
		. '</head><body><main><h1>دوره</h1></main></body></html>';

	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => $drifted_html,
	];

	$drift_audit = $rendered_tool->handle( [ 'action' => 'audit_stored_vs_rendered', 'post_id' => 10201, 'force_refresh' => true ] );
	$drift_codes = array_column( (array) ( $drift_audit['drifts'] ?? [] ), 'code' );
	test_assert_same( false, $drift_audit['in_sync'] ?? true, '10B.19: Drifted page reports in_sync=false' );
	test_assert_true( in_array( 'seo_title_drift', $drift_codes, true ), '10B.20: Detects seo_title_drift' );
	test_assert_true( in_array( 'meta_description_drift', $drift_codes, true ), '10B.21: Detects meta_description_drift' );
	test_assert_true( in_array( 'canonical_drift', $drift_codes, true ), '10B.22: Detects canonical_drift' );
	test_assert_true( in_array( 'robots_noindex_drift', $drift_codes, true ), '10B.23: Detects critical robots_noindex_drift' );
	test_assert_true( in_array( 'og_title_drift', $drift_codes, true ), '10B.24: Detects og_title_drift' );
	test_assert_true( in_array( 'schema_disable_not_effective', $drift_codes, true ), '10B.25: Detects disabled Article still rendered in HTML' );
	test_assert_true( in_array( 'schema_override_not_rendered', $drift_codes, true ), '10B.26: Detects missing Course MCP override in HTML' );
	test_assert_true( in_array( 'duplicate_rendered_schema_article', $drift_codes, true ), '10B.27: Detects duplicate Article JSON-LD nodes in live HTML' );

	// 2c. Template variables in stored title/desc should not cause false positive drift
	$adapter->update_field( 10201, 'title', '%title% | %sitename%' );
	$adapter->update_robots( 10201, [ 'index', 'follow' ] );
	$adapter->update_field( 10201, 'canonical', '' );
	$adapter->update_field( 10201, 'description', '' );
	$adapter->update_social( 10201, [ 'og_title' => '', 'og_description' => '' ] );
	Schema_Runtime::save_overrides( 10201, [ 'disabled_types' => [], 'disabled_ids' => [], 'entities' => [] ] );
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200 ],
		'body'     => '<!DOCTYPE html><html><head><title>دوره زبان انگلیسی کلام | سایت</title><meta name="robots" content="index, follow" /></head><body><main><h1>دوره</h1></main></body></html>',
	];
	$tpl_audit = $rendered_tool->handle( [ 'action' => 'audit_stored_vs_rendered', 'post_id' => 10201, 'force_refresh' => true ] );
	test_assert_same( true, $tpl_audit['in_sync'] ?? false, '10B.28: Template variable SEO title (%title%) does not trigger false positive drift' );

	// =========================================================================
	// 3. Cross-Adapter Conflict Detection (audit_adapter_conflicts)
	// =========================================================================
	$yoast = new Yoast_Adapter();
	$adapter->update_field( 10201, 'title', 'عنوان رنک‌مث' );
	$adapter->update_robots( 10201, [ 'index', 'follow' ] );
	$yoast->update_field( 10201, 'title', 'عنوان متضاد یوست' );
	$yoast->update_robots( 10201, [ 'noindex' ] );

	$site_health    = new Tool_Site_Health( $guard, $adapter, $logger );
	$conflict_audit = $site_health->handle( [ 'action' => 'audit_adapter_conflicts', 'post_id' => 10201 ] );
	test_assert_same( 1, (int) ( $conflict_audit['conflicting_post_count'] ?? 0 ), '10B.29: audit_adapter_conflicts detects cross-plugin stored meta conflict' );
	$mismatched = (array) ( $conflict_audit['conflicts'][0]['mismatched_fields'] ?? [] );
	test_assert_true( in_array( 'title', $mismatched, true ) && in_array( 'noindex', $mismatched, true ), '10B.30: Reports conflicting title and noindex across Rank Math and Yoast' );
	test_assert_same( 'high', $conflict_audit['findings'][0]['severity'] ?? '', '10B.31: Cross-adapter noindex conflict escalates finding severity to high' );

	// =========================================================================
	// 4. Adapter Compatibility & Regression Suite (Private/Draft/Password + Empty N/A + Persian UTF-8)
	// =========================================================================
	$GLOBALS['wp_test_posts'][10203] = new WP_Post(
		[
			'ID'            => 10203,
			'post_type'     => 'post',
			'post_status'   => 'private',
			'post_title'    => 'Private SEO Draft',
			'post_content'  => '<p>Secret</p>',
		]
	);
	$GLOBALS['wp_test_posts'][10204] = new WP_Post(
		[
			'ID'            => 10204,
			'post_type'     => 'post',
			'post_status'   => 'draft',
			'post_title'    => 'Unpublished Draft',
			'post_content'  => '<p>Draft</p>',
		]
	);
	$GLOBALS['wp_test_posts'][10205] = new WP_Post(
		[
			'ID'            => 10205,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_password' => 'secret123',
			'post_title'    => 'Password Protected Post',
			'post_content'  => '<p>Protected</p>',
		]
	);
	$GLOBALS['wp_test_posts'][10206] = new WP_Post(
		[
			'ID'            => 10206,
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => 'Empty Fresh Post',
			'post_content'  => '',
		]
	);

	// Private/Draft/Password permission gates (lesson from Yoast 28.9 REST access fixes)
	test_assert_error_code( 'mcp_private_post_forbidden', $guard->validate_post_access( 10203, false ), '10B.32: Private post blocked when allow_private_posts=false' );
	test_assert_error_code( 'mcp_private_post_forbidden', $guard->validate_post_access( 10204, false ), '10B.33: Draft post blocked when allow_private_posts=false' );
	test_assert_error_code( 'mcp_post_protected', $guard->validate_post_access( 10205, false ), '10B.34: Password-protected post always blocked' );

	// Enable allow_private_posts -> allowed for admin, still denied for subscriber without edit_post
	$settings                        = \WP_SEO_MCP\get_settings();
	$settings['allow_private_posts'] = true;
	update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );
	test_assert_true( $guard->validate_post_access( 10203, false ) instanceof WP_Post, '10B.35: Private post accessible when allow_private_posts=true and user has edit_post' );
	test_assert_true( $guard->validate_post_access( 10204, false ) instanceof WP_Post, '10B.35b: Draft post accessible when allow_private_posts=true and user has edit_post' );

	$GLOBALS['wp_test_users'][99]        = (object) [ 'ID' => 99, 'caps' => [ 'read' => true ] ];
	$GLOBALS['wp_test_current_user_id'] = 99;
	test_assert_error_code( 'mcp_capability_denied', $guard->validate_post_access( 10203, false ), '10B.36: Low-privilege user denied access to private post even when allow_private_posts=true' );
	test_assert_error_code( 'mcp_capability_denied', $guard->validate_post_access( 10204, false ), '10B.36b: Low-privilege user denied access to draft post even when allow_private_posts=true' );
	$GLOBALS['wp_test_current_user_id'] = 1;

	// All 5 adapters handle empty/missing postmeta gracefully + UTF-8 Persian round-trip parity
	/** @var SEO_Adapter_Interface[] $all_adapters */
	$all_adapters = [
		new Native_Adapter(),
		new RankMath_Adapter(),
		new Yoast_Adapter(),
		new SEOPress_Adapter(),
		new AIOSEO_Adapter(),
	];
	$persian_title = 'آموزش زبان انگلیسی در مشگین‌شهر — ویژه ۱۴۰۵';
	$persian_can   = 'https://example.com/%d8%af%d9%88%d8%b1%d9%87-%d8%b2%d8%a8%d8%a7%d9%86/';
	foreach ( $all_adapters as $ad ) {
		$pname      = $ad->get_provider_name();
		$empty_meta = $ad->get_meta( 10206 );
		test_assert_same( '', (string) ( $empty_meta['title'] ?? 'err' ), "10B.37[{$pname}]: Empty post returns clean empty string title without notices" );
		test_assert_true( is_array( $ad->get_robots( 10206 ) ) && is_array( $ad->get_post_schemas( 10206 ) ), "10B.38[{$pname}]: Empty post returns clean arrays for robots & schemas" );

		test_assert_true( $ad->update_field( 10206, 'title', $persian_title ), "10B.39[{$pname}]: Persists Persian UTF-8 SEO title" );
		test_assert_same( $persian_title, $ad->get_field( 10206, 'title' ), "10B.40[{$pname}]: Round-trips exact Persian UTF-8 SEO title" );
		test_assert_true( $ad->update_field( 10206, 'canonical', $persian_can ), "10B.41[{$pname}]: Persists percent-encoded Persian canonical URL" );
		test_assert_same( $persian_can, $ad->get_field( 10206, 'canonical' ), "10B.42[{$pname}]: Round-trips exact canonical URL without double-encoding" );
	}
}
