<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Gutenberg_Blocks;
use WP_SEO_MCP\Tools\Tool_Media_Alt;
use WP_SEO_MCP\Tools\Tool_Schema_Graph;

function run_v370_wave2_gutenberg_media_schema_tests(): void {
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
		'allowed_post_types' => [ 'post', 'page', 'attachment' ],
	] );

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$guard   = new Guard( $auth, $adapter );
	$logger  = new Audit_Logger( $adapter, $auth );

	// =========================================================================
	// PART A: Gutenberg Blocks Expansion
	// =========================================================================
	$gb_content = implode( "\n", [
		'<!-- wp:image {"id":802} -->',
		'<figure class="wp-block-image"><img src="https://example.com/a.jpg" alt="Old Alt"/></figure>',
		'<!-- /wp:image -->',
		'<!-- wp:list -->',
		'<ul><!-- wp:list-item --><li>آیتم اول</li><!-- /wp:list-item --><!-- wp:list-item --><li>آیتم دوم<ul><li>زیرآیتم</li></ul></li><!-- /wp:list-item --></ul>',
		'<!-- /wp:list -->',
		'<!-- wp:quote -->',
		'<blockquote class="wp-block-quote"><!-- wp:paragraph --><p>نقل‌قول داخلی</p><!-- /wp:paragraph --><cite>نویسنده قدیم</cite></blockquote>',
		'<!-- /wp:quote -->',
		'<!-- wp:details -->',
		'<details class="wp-block-details"><summary>عنوان آکاردئون</summary><!-- wp:paragraph --><p>متن داخلی</p><!-- /wp:paragraph --></details>',
		'<!-- /wp:details -->',
		'<!-- wp:table -->',
		'<figure class="wp-block-table"><table><thead><tr><th>ستون ۱</th><th>ستون ۲</th></tr></thead><tbody><tr><td>سلول A1</td><td>سلول A2</td></tr></tbody></table></figure>',
		'<!-- /wp:table -->',
	] );

	$GLOBALS['wp_test_posts'][801] = new WP_Post( [
		'ID'           => 801,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'wave2-gutenberg',
		'post_title'   => 'Wave 2 Gutenberg Test',
		'post_content' => $gb_content,
	] );

	$gb_tool = new Tool_Gutenberg_Blocks( $guard, $logger );
	$listed  = $gb_tool->execute( [ 'action' => 'list_blocks', 'post_id' => 801 ] );
	test_assert_true( ! is_wp_error( $listed ) && ! empty( $listed['is_gutenberg'] ), 'Wave2 GB list_blocks succeeds' );

	$by_path = [];
	foreach ( (array) ( $listed['blocks'] ?? [] ) as $b ) {
		$by_path[ (string) $b['block_path'] ] = $b;
	}
	test_assert_true( isset( $by_path['0'] ) && 'core/image' === $by_path['0']['block_name'], 'Wave2 GB core/image listed' );
	test_assert_true( isset( $by_path['1.0'] ) && ! empty( $by_path['1.0']['editable'] ), 'Wave2 GB core/list-item flat is editable' );
	test_assert_true( isset( $by_path['1.1'] ) && empty( $by_path['1.1']['editable'] ), 'Wave2 GB nested core/list-item is locked' );
	test_assert_true( isset( $by_path['2'] ) && 'نویسنده قدیم' === $by_path['2']['citation'], 'Wave2 GB core/quote citation listed' );
	test_assert_true( isset( $by_path['3'] ) && 'عنوان آکاردئون' === $by_path['3']['summary'], 'Wave2 GB core/details summary listed' );
	test_assert_true( isset( $by_path['4'] ) && 'سلول A2' === $by_path['4']['sections']['body'][0][1]['text'], 'Wave2 GB core/table cell listed' );

	// 1. core/image caption add + update + rollback
	$cap_add = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '0',
		'caption'    => 'توضیح <strong>تصویر</strong>',
	] );
	test_assert_true( ! is_wp_error( $cap_add ) && 'applied' === ( $cap_add['status'] ?? '' ), 'Wave2 GB core/image caption added' );
	test_assert_true( ! empty( $cap_add['verification']['verified'] ), 'Wave2 GB core/image caption verified' );
	test_assert_true( false !== strpos( $GLOBALS['wp_test_posts'][801]->post_content, '<figcaption class="wp-element-caption">توضیح <strong>تصویر</strong></figcaption>' ), 'Wave2 GB figcaption inserted' );

	$cap_rb = $logger->rollback( (int) $cap_add['log_id'] );
	test_assert_true( true === $cap_rb, 'Wave2 GB core/image caption rollback succeeds' );
	test_assert_true( false === strpos( $GLOBALS['wp_test_posts'][801]->post_content, '<figcaption' ), 'Wave2 GB figcaption removed on rollback' );

	// 2. core/list-item edit + rollback
	$li_upd = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '1.0',
		'text'       => 'آیتم <em>ویرایش‌شده</em>',
	] );
	test_assert_true( ! is_wp_error( $li_upd ) && ! empty( $li_upd['verification']['verified'] ), 'Wave2 GB core/list-item updated & verified' );
	$li_rb = $logger->rollback( (int) $li_upd['log_id'] );
	test_assert_true( true === $li_rb, 'Wave2 GB core/list-item rollback succeeds' );
	test_assert_true( false !== strpos( $GLOBALS['wp_test_posts'][801]->post_content, '<li>آیتم اول</li>' ), 'Wave2 GB core/list-item original restored' );

	// 3. core/quote citation edit + innerBlocks text rejection
	$quote_bad = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '2',
		'text'       => 'Should fail',
	] );
	test_assert_true( is_wp_error( $quote_bad ) && 'mcp_quote_has_inner_blocks' === $quote_bad->get_error_code(), 'Wave2 GB core/quote rejects text when innerBlocks exist' );

	$quote_ok = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '2',
		'citation'   => 'نویسنده جدید',
	] );
	test_assert_true( ! is_wp_error( $quote_ok ) && ! empty( $quote_ok['verification']['verified'] ), 'Wave2 GB core/quote citation updated & verified' );

	// 4. core/details summary edit
	$det_ok = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '3',
		'summary'    => 'عنوان جدید آکاردئون',
	] );
	test_assert_true( ! is_wp_error( $det_ok ) && ! empty( $det_ok['verification']['verified'] ), 'Wave2 GB core/details summary updated & verified' );

	// 5. core/table cell update + out-of-bounds rejection
	$tbl_oob = $gb_tool->execute( [
		'action'        => 'update_block',
		'post_id'       => 801,
		'block_path'    => '4',
		'table_section' => 'body',
		'row'           => 5,
		'col'           => 0,
		'text'          => 'OOB',
	] );
	test_assert_true( is_wp_error( $tbl_oob ) && 'mcp_table_cell_out_of_bounds' === $tbl_oob->get_error_code(), 'Wave2 GB core/table rejects out-of-bounds cell' );

	$tbl_ok = $gb_tool->execute( [
		'action'        => 'update_block',
		'post_id'       => 801,
		'block_path'    => '4',
		'table_section' => 'body',
		'row'           => 0,
		'col'           => 1,
		'text'          => 'سلول جدید',
	] );
	test_assert_true( ! is_wp_error( $tbl_ok ) && ! empty( $tbl_ok['verification']['verified'] ), 'Wave2 GB core/table cell updated & verified' );

	// 6. Atomic_Lock contention on Gutenberg live write
	$lock_key   = 'wp_seo_mcp_post_mut_801';
	$lock_token = Atomic_Lock::acquire( $lock_key, 30, 0 );
	$locked_res = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '3',
		'summary'    => 'Blocked by lock',
	] );
	Atomic_Lock::release( $lock_key, (string) $lock_token );
	test_assert_true( is_wp_error( $locked_res ) && 'mcp_concurrent_mutation' === $locked_res->get_error_code(), 'Wave2 GB live write blocked when Atomic_Lock held' );

	// 7. Staging -> apply_staged + Read-After-Write verification
	$settings                   = get_option( 'wp_seo_mcp_settings', [] );
	$settings['execution_mode'] = 'staging';
	update_option( 'wp_seo_mcp_settings', $settings );

	$staged_gb = $gb_tool->execute( [
		'action'     => 'update_block',
		'post_id'    => 801,
		'block_path' => '3',
		'summary'    => 'عنوان استیج‌شده',
	] );
	test_assert_true( ! is_wp_error( $staged_gb ) && 'pending_approval' === ( $staged_gb['status'] ?? '' ), 'Wave2 GB staging returns pending_approval' );
	$applied_gb = $logger->apply_staged( (int) $staged_gb['log_id'] );
	test_assert_true( true === $applied_gb, 'Wave2 GB apply_staged succeeded' );

	$settings['execution_mode'] = 'live_safe';
	update_option( 'wp_seo_mcp_settings', $settings );

	// =========================================================================
	// PART B: Complete Media Metadata Editing
	// =========================================================================
	$GLOBALS['wp_test_posts'][802] = new WP_Post( [
		'ID'             => 802,
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'image/jpeg',
		'post_name'      => 'sample-image',
		'post_title'     => 'عنوان اولیه تصویر',
		'post_excerpt'   => 'کپشن اولیه',
		'post_content'   => 'توضیح اولیه',
	] );

	$media_tool = new Tool_Media_Alt( $guard, $logger );

	// Negative checks
	$no_fields = $media_tool->handle_update( [ 'attachment_id' => 802 ] );
	test_assert_true( is_wp_error( $no_fields ) && 'mcp_no_media_fields' === $no_fields->get_error_code(), 'Wave2 Media rejects empty field set' );

	$empty_title = $media_tool->handle_update( [ 'attachment_id' => 802, 'title' => '   ' ] );
	test_assert_true( is_wp_error( $empty_title ) && 'mcp_empty_title' === $empty_title->get_error_code(), 'Wave2 Media rejects empty title' );

	// Alt-only backward-compatible path (media:alt)
	$alt_only = $media_tool->handle_update( [ 'attachment_id' => 802, 'alt_text' => 'متن جایگزین تست' ] );
	test_assert_true( ! is_wp_error( $alt_only ) && 'applied' === ( $alt_only['status'] ?? '' ), 'Wave2 Media alt-only applied' );
	$alt_log = $logger->get_log( (int) $alt_only['log_id'] );
	test_assert_true( 'media:alt' === ( $alt_log['field_key'] ?? '' ), 'Wave2 Media alt-only uses media:alt field_key' );

	// Multi-field update (media:fields) with XSS stripping
	$multi = $media_tool->handle_update( [
		'attachment_id' => 802,
		'alt_text'      => 'آلت جدید',
		'title'         => 'عنوان جدید <script>alert(1)</script>',
		'caption'       => 'کپشن جدید',
		'description'   => 'توضیحات کامل تصویر',
	] );
	test_assert_true( ! is_wp_error( $multi ) && 'applied' === ( $multi['status'] ?? '' ), 'Wave2 Media multi-field applied' );
	test_assert_true( ! empty( $multi['verification']['verified'] ), 'Wave2 Media multi-field verified' );
	$multi_log = $logger->get_log( (int) $multi['log_id'] );
	test_assert_true( 'media:fields' === ( $multi_log['field_key'] ?? '' ), 'Wave2 Media multi-field uses media:fields' );
	test_assert_true( 'عنوان جدید' === $GLOBALS['wp_test_posts'][802]->post_title, 'Wave2 Media XSS stripped from title' );
	test_assert_true( 'sample-image' === $GLOBALS['wp_test_posts'][802]->post_name, 'Wave2 Media post_name immutable' );

	// Conflict rollback -> force=true rollback
	$GLOBALS['wp_test_posts'][802]->post_title = 'ویرایش دستی';
	$conflict_rb = $logger->rollback( (int) $multi['log_id'], false );
	test_assert_true( is_wp_error( $conflict_rb ) && 'mcp_rollback_conflict' === $conflict_rb->get_error_code(), 'Wave2 Media detects manual edit conflict' );

	$forced_rb = $logger->rollback( (int) $multi['log_id'], true );
	test_assert_true( true === $forced_rb, 'Wave2 Media force=true rollback succeeds' );
	test_assert_true( 'عنوان اولیه تصویر' === $GLOBALS['wp_test_posts'][802]->post_title, 'Wave2 Media original title restored' );

	// Staging -> apply_staged for media:fields
	$settings['execution_mode'] = 'staging';
	update_option( 'wp_seo_mcp_settings', $settings );
	$staged_media = $media_tool->handle_update( [
		'attachment_id' => 802,
		'caption'       => 'کپشن استیج‌شده',
	] );
	test_assert_true( ! is_wp_error( $staged_media ) && 'staged_for_approval' === ( $staged_media['status'] ?? '' ), 'Wave2 Media staging returns staged_for_approval' );
	$applied_media = $logger->apply_staged( (int) $staged_media['log_id'] );
	test_assert_true( true === $applied_media, 'Wave2 Media apply_staged succeeded' );
	test_assert_true( 'کپشن استیج‌شده' === $GLOBALS['wp_test_posts'][802]->post_excerpt, 'Wave2 Media staged caption persisted' );

	$settings['execution_mode'] = 'live_safe';
	update_option( 'wp_seo_mcp_settings', $settings );

	// =========================================================================
	// PART C: Schema Graph Expansion & Text Patching
	// =========================================================================
	$GLOBALS['wp_test_posts'][803] = new WP_Post( [
		'ID'          => 803,
		'post_type'   => 'post',
		'post_status' => 'publish',
		'post_name'   => 'wave2-schema',
		'post_title'  => 'Wave 2 Schema Test',
	] );

	$schema_tool = new Tool_Schema_Graph( $guard, $logger, $adapter );

	// Validation negative checks
	$bad_article = $schema_tool->handle( [
		'action'      => 'upsert_entity',
		'post_id'     => 803,
		'entity_key'  => 'art_bad',
		'schema_type' => 'Article',
		'fields'      => [ 'description' => 'No headline' ],
	] );
	test_assert_true( is_wp_error( $bad_article ) && 'mcp_missing_article_headline' === $bad_article->get_error_code(), 'Wave2 Schema Article requires headline' );

	$bad_howto = $schema_tool->handle( [
		'action'      => 'upsert_entity',
		'post_id'     => 803,
		'entity_key'  => 'ht_bad',
		'schema_type' => 'HowTo',
		'fields'      => [ 'name' => 'How to test', 'steps' => [] ],
	] );
	test_assert_true( is_wp_error( $bad_howto ) && 'mcp_missing_howto_steps' === $bad_howto->get_error_code(), 'Wave2 Schema HowTo requires steps' );

	// Upsert Article, HowTo, Service, Organization
	$art_ok = $schema_tool->handle( [
		'action'      => 'upsert_entity',
		'post_id'     => 803,
		'entity_key'  => 'art_main',
		'schema_type' => 'Article',
		'fields'      => [ 'headline' => 'راهنمای کامل سئو', 'author_name' => 'علی', 'keywords' => [ 'SEO', 'WordPress' ] ],
	] );
	test_assert_true( ! is_wp_error( $art_ok ) && ! empty( $art_ok['verification']['verified'] ), 'Wave2 Schema Article upserted & verified' );

	$ht_ok = $schema_tool->handle( [
		'action'      => 'upsert_entity',
		'post_id'     => 803,
		'entity_key'  => 'ht_main',
		'schema_type' => 'HowTo',
		'fields'      => [
			'name'  => 'نحوه نصب افزونه',
			'steps' => [ [ 'name' => 'گام ۱', 'text' => 'فایل را آپلود کنید' ] ],
		],
	] );
	test_assert_true( ! is_wp_error( $ht_ok ) && 'HowToStep' === ( $ht_ok['overrides']['entities']['ht_main']['step'][0]['@type'] ?? '' ), 'Wave2 Schema HowTo builds HowToStep' );

	$svc_ok = $schema_tool->handle( [
		'action'      => 'upsert_entity',
		'post_id'     => 803,
		'entity_key'  => 'svc_main',
		'schema_type' => 'Service',
		'fields'      => [ 'name' => 'سئو تکنیکال', 'serviceType' => 'SEO', 'provider_name' => 'کالام' ],
	] );
	test_assert_true( ! is_wp_error( $svc_ok ) && 'Service' === ( $svc_ok['overrides']['entities']['svc_main']['@type'] ?? '' ), 'Wave2 Schema Service upserted' );

	$org_ok = $schema_tool->handle( [
		'action'      => 'upsert_entity',
		'post_id'     => 803,
		'entity_key'  => 'org_main',
		'schema_type' => 'Organization',
		'fields'      => [ 'name' => 'Kalam Co', 'url' => 'https://example.com', 'sameAs' => [ 'https://x.com/kalam', 'javascript:alert(1)' ] ],
	] );
	test_assert_true( ! is_wp_error( $org_ok ) && 1 === count( $org_ok['overrides']['entities']['org_main']['sameAs'] ?? [] ), 'Wave2 Schema Organization filters unsafe sameAs URLs' );

	// patch_entity_text validation + live runtime application
	$bad_patch_field = $schema_tool->handle( [
		'action'      => 'patch_entity_text',
		'post_id'     => 803,
		'patch_key'   => 'bad_key',
		'target_type' => 'Article',
		'text_fields' => [ '@id' => 'https://evil.com' ],
	] );
	test_assert_true( is_wp_error( $bad_patch_field ) && 'mcp_invalid_patch_field' === $bad_patch_field->get_error_code(), 'Wave2 Schema patch_entity_text rejects non-text field' );

	$patch_art = $schema_tool->handle( [
		'action'      => 'patch_entity_text',
		'post_id'     => 803,
		'patch_key'   => 'patch_article',
		'target_type' => 'Article',
		'text_fields' => [ 'headline' => 'تیتر پچ‌شده مقاله', 'description' => 'توضیح پچ‌شده' ],
	] );
	test_assert_true( ! is_wp_error( $patch_art ) && ! empty( $patch_art['verification']['verified'] ), 'Wave2 Schema patch_entity_text applied & verified' );

	// Also patch protected Organization node (must patch text without deleting node)
	$patch_org = $schema_tool->handle( [
		'action'             => 'patch_entity_text',
		'post_id'            => 803,
		'patch_key'          => 'patch_org',
		'target_type'        => 'Organization',
		'target_id_contains' => '#org',
		'text_fields'        => [ 'alternateName' => 'برند کالام' ],
	] );
	test_assert_true( ! is_wp_error( $patch_org ) && 'applied' === ( $patch_org['status'] ?? '' ), 'Wave2 Schema patch_entity_text for Organization applied' );

	$GLOBALS['wp_test_queried_post_id'] = 803;
	$runtime                            = new Schema_Runtime( 'rank_math' );

	// 1) Rank Math filter_json_ld()
	$rm_input = [
		'richSnippet'  => [ '@type' => 'Article', '@id' => 'https://example.com/#article', 'headline' => 'تیتر قدیمی' ],
		'organization' => [ '@type' => 'Organization', '@id' => 'https://example.com/#org', 'name' => 'Org' ],
	];
	$rm_out = $runtime->filter_json_ld( $rm_input );
	test_assert_true( 'تیتر پچ‌شده مقاله' === ( $rm_out['richSnippet']['headline'] ?? '' ), 'Wave2 Schema_Runtime::filter_json_ld patches Article headline' );
	test_assert_true( 'برند کالام' === ( $rm_out['organization']['alternateName'] ?? '' ), 'Wave2 Schema_Runtime::filter_json_ld patches protected Organization' );

	// 2) Yoast/AIOSEO filter_indexed_graph()
	$yoast_in = [
		[ '@type' => 'Article', '@id' => 'https://example.com/#article', 'headline' => 'قدیمی' ],
		[ '@type' => 'Organization', '@id' => 'https://example.com/#org', 'name' => 'Org' ],
	];
	$yoast_out = $runtime->filter_indexed_graph( $yoast_in );
	test_assert_true( 'تیتر پچ‌شده مقاله' === ( $yoast_out[0]['headline'] ?? '' ), 'Wave2 Schema_Runtime::filter_indexed_graph patches Article' );
	test_assert_true( 'برند کالام' === ( $yoast_out[1]['alternateName'] ?? '' ), 'Wave2 Schema_Runtime::filter_indexed_graph patches Organization' );

	// 3) SEOPress filter_seopress_jsons() with @graph JSON string
	$sp_payload = wp_json_encode( [
		'@context' => 'https://schema.org',
		'@graph'   => [
			[ '@type' => 'Article', '@id' => 'https://example.com/#article', 'headline' => 'قدیمی' ],
			[ '@type' => 'Organization', '@id' => 'https://example.com/#org', 'name' => 'Org' ],
		],
	] );
	$sp_out     = $runtime->filter_seopress_jsons( [ '<script type="application/ld+json">' . $sp_payload . '</script>' ] );
	$sp_json    = preg_replace( '/^<script[^>]*>|<\/script>$/i', '', (string) $sp_out[0] );
	$sp_decoded = json_decode( (string) $sp_json, true );
	test_assert_true( 'تیتر پچ‌شده مقاله' === ( $sp_decoded['@graph'][0]['headline'] ?? '' ), 'Wave2 Schema_Runtime::filter_seopress_jsons patches Article' );
	test_assert_true( 'برند کالام' === ( $sp_decoded['@graph'][1]['alternateName'] ?? '' ), 'Wave2 Schema_Runtime::filter_seopress_jsons patches Organization' );

	// Rollback patch_org
	$rb_patch = $logger->rollback( (int) $patch_org['log_id'] );
	test_assert_true( true === $rb_patch, 'Wave2 Schema patch_entity_text rollback succeeds' );
	$after_rb = Schema_Runtime::get_overrides( 803 );
	test_assert_true( ! isset( $after_rb['text_patches']['patch_org'] ), 'Wave2 Schema patch_org removed after rollback' );
}
