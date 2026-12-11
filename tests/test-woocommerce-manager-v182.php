<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\RankMath_Redirect_Adapter;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Bulk_Operations;
use WP_SEO_MCP\Tools\Tool_WooCommerce_Manager;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

function run_woocommerce_manager_v182_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [
			'edit_post'         => true,
			'edit_posts'        => true,
			'edit_others_posts' => true,
			'manage_options'    => true,
			'unfiltered_html'   => false,
		],
	];
	wp_set_current_user( 1 );

	$adapter     = new Native_Adapter();
	$redir       = new RankMath_Redirect_Adapter();
	$auth        = new Auth();
	$guard       = new Guard( $auth );
	$logger      = new Audit_Logger( $adapter, $auth, $redir );
	$indexer     = new Content_Indexer( $guard, $adapter );
	$link_engine = new Internal_Link_Engine( $indexer );
	$runner      = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth, $redir, $indexer, $link_engine );

	$wc_audit   = new Tool_WooCommerce_SEO( $guard, $adapter );
	$wc_manager = new Tool_WooCommerce_Manager( $guard, $adapter, $logger, $redir );
	$bulk_tool  = new Tool_Bulk_Operations( $guard, $runner, $logger );

	// =========================================================================
	// 1. Inactive WooCommerce & Mode / Type / Lock Guards
	// =========================================================================
	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'read_only',
			'allowed_post_types' => [ 'post', 'page', 'product' ],
		]
	);
	$auth->set_client_context( 'tok_content', [ 'read_only', 'meta_write', 'content_write' ] );

	$inactive = $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 901, 'sku' => 'SKU-901' ] );
	test_assert_true( is_array( $inactive ) && false === ( $inactive['available'] ?? true ), 'manage_woocommerce_seo returns available=false when WooCommerce is inactive' );

	// Activate WooCommerce product post type + product_brand taxonomy.
	$GLOBALS['wp_test_post_types'] = [ 'post', 'page', 'product' ];

	$ro_res = $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 901, 'sku' => 'SKU-901' ] );
	test_assert_error_code( 'mcp_read_only_mode', $ro_res, 'manage_woocommerce_seo blocks writes in read_only mode' );

	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page', 'product' ],
		]
	);

	// Seed regular post, products, attachments, and brands.
	$GLOBALS['wp_test_posts'][900] = new WP_Post( [ 'ID' => 900, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Regular Post', 'post_name' => 'regular-post' ] );
	$GLOBALS['wp_test_posts'][901] = new WP_Post(
		[
			'ID'           => 901,
			'post_type'    => 'product',
			'post_status'  => 'publish',
			'post_title'   => 'کفش رانینگ حرفه‌ای',
			'post_name'    => 'pro-running-shoe',
			'post_excerpt' => 'خلاصه اولیه',
			'post_content' => '<p>توضیح اولیه محصول</p>',
		]
	);
	$GLOBALS['wp_test_post_meta'][901] = [
		'_price'                 => '1800000',
		'_sku'                   => 'SKU-OLD-901',
		'_global_unique_id'      => '6260000000901',
		'_stock_status'          => 'instock',
		'_thumbnail_id'          => 951,
		'_product_image_gallery' => '952',
	];

	$GLOBALS['wp_test_posts'][902] = new WP_Post(
		[
			'ID'           => 902,
			'post_type'    => 'product',
			'post_status'  => 'publish',
			'post_title'   => 'محصول دوم المنتوری',
			'post_name'    => 'elementor-product',
			'post_excerpt' => 'خلاصه دوم',
			'post_content' => '<p>متن المنتوری</p>',
		]
	);
	$GLOBALS['wp_test_post_meta'][902] = [
		'_price'              => '2200000',
		'_sku'                => 'SKU-TAKEN-902',
		'_stock_status'       => 'outofstock',
		'_elementor_edit_mode'=> 'builder',
		'_thumbnail_id'       => 953,
	];

	// Trashed product holding SKU-TRASHED should NOT trigger duplicate SKU conflict.
	$GLOBALS['wp_test_posts'][903]     = new WP_Post( [ 'ID' => 903, 'post_type' => 'product', 'post_status' => 'trash', 'post_title' => 'Trashed', 'post_name' => 'trashed-prod' ] );
	$GLOBALS['wp_test_post_meta'][903] = [ '_sku' => 'SKU-TRASHED' ];

	// Locked product for edit-lock protection.
	$GLOBALS['wp_test_posts'][904]     = new WP_Post( [ 'ID' => 904, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Locked Product', 'post_name' => 'locked-prod' ] );
	$GLOBALS['wp_test_post_meta'][904] = [ '_edit_lock' => time() . ':2', '_stock_status' => 'instock' ];

	// Attachments 951, 952 (belong to 901), 953 (belongs to 902), 959 (unrelated).
	foreach ( [ 951, 952, 953, 959 ] as $aid ) {
		$GLOBALS['wp_test_posts'][ $aid ]     = new WP_Post( [ 'ID' => $aid, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ] );
		$GLOBALS['wp_test_post_meta'][ $aid ] = [ '_wp_attachment_image_alt' => '' ];
	}

	test_assert_error_code( 'mcp_not_a_product', $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 900, 'sku' => 'X' ] ), 'manage_woocommerce_seo rejects non-product post' );
	test_assert_error_code( 'mcp_post_locked', $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 904, 'sku' => 'X' ] ), 'manage_woocommerce_seo rejects locked product' );

	// =========================================================================
	// 2. update_identifiers: SKU uniqueness, brand validation, apply & rollback
	// =========================================================================
	$dup_sku = $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 901, 'sku' => 'SKU-TAKEN-902' ] );
	test_assert_error_code( 'mcp_woo_duplicate_sku', $dup_sku, 'update_identifiers blocks duplicate SKU owned by another published product' );

	$no_brand_tax = $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 901, 'brand_slug' => 'nike' ] );
	test_assert_error_code( 'mcp_woo_brand_taxonomy_missing', $no_brand_tax, 'update_identifiers returns mcp_woo_brand_taxonomy_missing when product_brand is unregistered' );

	$GLOBALS['wp_test_taxonomies'] = [ 'product_brand' ];
	$GLOBALS['wp_test_terms'][801] = new WP_Term( [ 'term_id' => 801, 'name' => 'Nike', 'slug' => 'nike', 'taxonomy' => 'product_brand' ] );
	$GLOBALS['wp_test_terms'][802] = new WP_Term( [ 'term_id' => 802, 'name' => 'Adidas', 'slug' => 'adidas', 'taxonomy' => 'product_brand' ] );

	$bad_brand = $wc_manager->handle( [ 'action' => 'update_identifiers', 'product_id' => 901, 'brand_slug' => 'nonexistent' ] );
	test_assert_error_code( 'mcp_woo_brand_not_found', $bad_brand, 'update_identifiers rejects nonexistent brand_slug' );

	$id_res = $wc_manager->handle(
		[
			'action'           => 'update_identifiers',
			'product_id'       => 901,
			'sku'              => 'SKU-TRASHED',
			'global_unique_id' => '6260000009999',
			'brand_slug'       => 'nike',
		]
	);
	test_assert_same( 'applied', $id_res['status'] ?? '', 'update_identifiers applies SKU (reusing trashed SKU), GTIN, and brand_slug' );
	test_assert_same( 'SKU-TRASHED', get_post_meta( 901, '_sku', true ), 'SKU updated on product 901' );
	test_assert_same( '6260000009999', get_post_meta( 901, '_global_unique_id', true ), 'GTIN updated on product 901' );
	test_assert_same( [ 'nike' ], wp_get_object_terms( 901, 'product_brand', [ 'fields' => 'slugs' ] ), 'product_brand term assigned' );

	$id_unchanged = $wc_manager->handle(
		[
			'action'           => 'update_identifiers',
			'product_id'       => 901,
			'sku'              => 'SKU-TRASHED',
			'global_unique_id' => '6260000009999',
			'brand_slug'       => 'nike',
		]
	);
	test_assert_same( 'unchanged', $id_unchanged['status'] ?? '', 'update_identifiers returns unchanged when values match live state' );

	// Conflict detection + force rollback for identifiers.
	$id_log_id = (int) ( $id_res['log_id'] ?? 0 );
	update_post_meta( 901, '_sku', 'MANUAL-EDIT' );
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_log_id, false ), 'rollback detects manual SKU edit conflict' );
	$forced_rb = $logger->rollback( $id_log_id, true );
	test_assert_true( true === $forced_rb, 'force rollback succeeds for woo:identifiers' );
	test_assert_same( 'SKU-OLD-901', get_post_meta( 901, '_sku', true ), 'SKU restored after rollback' );
	test_assert_same( '6260000000901', get_post_meta( 901, '_global_unique_id', true ), 'GTIN restored after rollback' );
	test_assert_same( [], wp_get_object_terms( 901, 'product_brand', [ 'fields' => 'slugs' ] ), 'product_brand cleared after rollback' );

	// =========================================================================
	// 3. update_copy: Elementor lock, short & long description + rollback
	// =========================================================================
	$elem_blocked = $wc_manager->handle(
		[
			'action'      => 'update_copy',
			'product_id'  => 902,
			'description' => '<p>بازنویسی متن المنتور</p>',
		]
	);
	test_assert_error_code( 'mcp_elementor_locked', $elem_blocked, 'update_copy blocks long description on Elementor product' );

	$elem_short = $wc_manager->handle(
		[
			'action'            => 'update_copy',
			'product_id'        => 902,
			'short_description' => '<p>خلاصه جدید محصول المنتوری</p>',
		]
	);
	test_assert_same( 'applied', $elem_short['status'] ?? '', 'update_copy allows short_description on Elementor product' );
	test_assert_same( '<p>خلاصه جدید محصول المنتوری</p>', $GLOBALS['wp_test_posts'][902]->post_excerpt, 'short_description updated on Elementor product' );

	$copy_res = $wc_manager->handle(
		[
			'action'            => 'update_copy',
			'product_id'        => 901,
			'short_description' => '<p>خلاصه بهینه سئو</p>',
			'description'       => '<p>توضیحات کامل و تخصصی محصول با ویژگی‌ها</p>',
		]
	);
	test_assert_same( 'applied', $copy_res['status'] ?? '', 'update_copy applies both short and long descriptions on classic product' );
	test_assert_same( 2, count( $copy_res['log_ids'] ?? [] ), 'update_copy records 2 separate audit logs' );
	test_assert_same( '<p>خلاصه بهینه سئو</p>', $GLOBALS['wp_test_posts'][901]->post_excerpt, 'post_excerpt updated' );
	test_assert_same( '<p>توضیحات کامل و تخصصی محصول با ویژگی‌ها</p>', $GLOBALS['wp_test_posts'][901]->post_content, 'post_content updated' );

	foreach ( (array) $copy_res['log_ids'] as $cid ) {
		test_assert_true( true === $logger->rollback( (int) $cid, false ), "update_copy log #{$cid} rolls back cleanly" );
	}
	test_assert_same( 'خلاصه اولیه', $GLOBALS['wp_test_posts'][901]->post_excerpt, 'post_excerpt restored' );
	test_assert_same( '<p>توضیح اولیه محصول</p>', $GLOBALS['wp_test_posts'][901]->post_content, 'post_content restored' );

	// =========================================================================
	// 4. update_gallery_alts + Tool_WooCommerce_SEO recommended_action parity
	// =========================================================================
	$audit_901 = $wc_audit->handle( [ 'action' => 'audit_products', 'product_id' => 901 ] );
	$alt_find  = null;
	foreach ( ( $audit_901['findings'] ?? [] ) as $f ) {
		if ( 'product_images_missing_alt' === ( $f['issue'] ?? '' ) ) {
			$alt_find = $f;
			break;
		}
	}
	test_assert_true( is_array( $alt_find ), 'audit_products flags product_images_missing_alt on product 901' );
	$rec_params = $alt_find['recommended_action']['params'] ?? [];
	test_assert_true( isset( $rec_params['gallery_alts'] ) && is_array( $rec_params['gallery_alts'] ), 'recommended_action.params uses gallery_alts key matching Tool_WooCommerce_Manager schema' );
	test_assert_same( 951, $rec_params['gallery_alts'][0]['attachment_id'] ?? 0, 'gallery_alts template includes attachment_id=951' );
	test_assert_true( array_key_exists( 'alt_text', $rec_params['gallery_alts'][0] ?? [] ), 'gallery_alts template includes alt_text key' );

	$bad_att = $wc_manager->handle(
		[
			'action'       => 'update_gallery_alts',
			'product_id'   => 901,
			'gallery_alts' => [ [ 'attachment_id' => 959, 'alt_text' => 'نامربوط' ] ],
		]
	);
	test_assert_error_code( 'mcp_woo_invalid_gallery_attachment', $bad_att, 'update_gallery_alts rejects attachment not belonging to product' );

	$empty_alt = $wc_manager->handle(
		[
			'action'       => 'update_gallery_alts',
			'product_id'   => 901,
			'gallery_alts' => [ [ 'attachment_id' => 951, 'alt_text' => '   ' ] ],
		]
	);
	test_assert_error_code( 'mcp_empty_alt', $empty_alt, 'update_gallery_alts rejects empty alt_text' );

	$alt_res = $wc_manager->handle(
		[
			'action'       => 'update_gallery_alts',
			'product_id'   => 901,
			'gallery_alts' => [
				[ 'attachment_id' => 951, 'alt_text' => 'نمای جلوی کفش رانینگ' ],
				[ 'attachment_id' => 952, 'alt_text' => 'نمای جانبی زیره کفش' ],
			],
		]
	);
	test_assert_same( 'applied', $alt_res['status'] ?? '', 'update_gallery_alts applies featured and gallery ALTs' );
	test_assert_same( 'نمای جلوی کفش رانینگ', get_post_meta( 951, '_wp_attachment_image_alt', true ), 'featured image ALT saved' );
	test_assert_same( 'نمای جانبی زیره کفش', get_post_meta( 952, '_wp_attachment_image_alt', true ), 'gallery image ALT saved' );

	$alt_rb = $logger->rollback( (int) ( $alt_res['log_id'] ?? 0 ), false );
	test_assert_true( true === $alt_rb, 'update_gallery_alts rolls back cleanly' );
	test_assert_same( '', (string) get_post_meta( 951, '_wp_attachment_image_alt', true ), 'featured image ALT reverted' );
	test_assert_same( '', (string) get_post_meta( 952, '_wp_attachment_image_alt', true ), 'gallery image ALT reverted' );

	// =========================================================================
	// 5. set_oos_strategy: technical_admin scope, stock guard, always staged
	// =========================================================================
	$oos_no_scope = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'noindex_follow' ] );
	test_assert_error_code( 'mcp_insufficient_scope', $oos_no_scope, 'set_oos_strategy requires technical_admin scope' );

	$auth->set_client_context( 'tok_admin', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );

	$oos_instock = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 901, 'oos_strategy' => 'noindex_follow' ] );
	test_assert_error_code( 'mcp_woo_product_in_stock', $oos_instock, 'set_oos_strategy blocks noindex_follow on instock product' );

	$oos_robots = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'noindex_follow' ] );
	test_assert_same( 'staged_for_approval', $oos_robots['status'] ?? '', 'set_oos_strategy(noindex_follow) is always staged even in live_safe mode' );
	$oos_log_id = (int) ( $oos_robots['log_id'] ?? 0 );
	$approved   = $logger->apply_staged( $oos_log_id );
	test_assert_true( true === $approved, 'apply_staged executes staged woo:robots strategy cleanly' );
	test_assert_same( [ 'follow', 'noindex' ], $adapter->get_robots( 902 ), 'robots updated to follow,noindex after approval' );
	test_assert_true( true === $logger->rollback( $oos_log_id, false ), 'woo:robots rolls back cleanly' );

	// Redirect / 410 OOS strategies.
	$missing_url = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'redirect_301' ] );
	test_assert_error_code( 'mcp_missing_replacement_url', $missing_url, 'redirect_301 requires replacement_url' );

	$ext_url = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'redirect_301', 'replacement_url' => 'https://evil.example.org/p' ] );
	test_assert_error_code( 'mcp_external_redirect_blocked', $ext_url, 'redirect_301 blocks external replacement_url' );

	$self_loop = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'redirect_301', 'replacement_url' => '/elementor-product/' ] );
	test_assert_error_code( 'mcp_redirect_self_loop', $self_loop, 'redirect_301 blocks self-loop replacement_url' );

	$oos_301 = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'redirect_301', 'replacement_url' => '/pro-running-shoe/' ] );
	test_assert_same( 'staged_for_approval', $oos_301['status'] ?? '', 'redirect_301 stages redirect:create proposal' );
	test_assert_same( 301, $oos_301['header_code'] ?? 0, 'redirect_301 sets header_code=301' );

	$oos_410 = $wc_manager->handle( [ 'action' => 'set_oos_strategy', 'product_id' => 902, 'oos_strategy' => 'gone_410' ] );
	test_assert_same( 'staged_for_approval', $oos_410['status'] ?? '', 'gone_410 stages without replacement_url' );
	test_assert_same( 410, $oos_410['header_code'] ?? 0, 'gone_410 sets header_code=410' );

	// =========================================================================
	// 6. bulk_woo_products: dry_run, stepped execution, error isolation, rollback
	// =========================================================================
	$dry = $bulk_tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_woo_products',
			'dry_run'  => true,
			'items'    => [
				[ 'product_id' => 901, 'sku' => 'SKU-BULK-UNIQUE', 'seo_title' => 'عنوان سئو محصول 901' ],
				[ 'product_id' => 902, 'sku' => 'SKU-BULK-UNIQUE' ], // Duplicate within same dry-run batch
			],
		]
	);
	test_assert_same( 'simulated', $dry['status'] ?? '', 'bulk_woo_products dry_run simulates cleanly' );
	test_assert_same( 1, $dry['succeeded_items'] ?? 0, 'dry_run succeeds for first unique SKU item' );
	test_assert_same( 1, $dry['failed_items'] ?? 0, 'dry_run catches intra-batch duplicate SKU' );
	test_assert_same( 'mcp_woo_duplicate_sku', $dry['results'][1]['code'] ?? '', 'dry_run returns mcp_woo_duplicate_sku for second item' );

	$job = $bulk_tool->handle(
		[
			'action'   => 'create_job',
			'job_type' => 'bulk_woo_products',
			'items'    => [
				[
					'product_id'        => 901,
					'seo_title'         => 'خرید کفش رانینگ حرفه‌ای',
					'sku'               => 'SKU-BULK-901',
					'brand_slug'        => 'adidas',
					'short_description' => '<p>خلاصه گروهی 901</p>',
					'gallery_alts'      => [ [ 'attachment_id' => 951, 'alt_text' => 'تصویر اصلی کفش آدیداس' ] ],
				],
				[
					'product_id' => 904, // Locked product -> isolated error
					'sku'        => 'SKU-LOCKED-904',
				],
				[
					'product_id'          => 902, // Elementor long description -> isolated error
					'product_description' => '<p>نباید روی المنتور نوشته شود</p>',
				],
			],
		]
	);
	$batch_id = (string) ( $job['batch_id'] ?? '' );
	test_assert_true( '' !== $batch_id, 'bulk_woo_products job created with batch_id' );

	$step = $bulk_tool->handle( [ 'action' => 'run_step', 'batch_id' => $batch_id, 'step_size' => 5 ] );
	test_assert_same( 'completed', $step['status'] ?? '', 'bulk_woo_products job completes' );
	test_assert_same( 1, $step['succeeded_items'] ?? 0, 'bulk_woo_products succeeds for valid product 901' );
	test_assert_same( 2, $step['failed_items'] ?? 0, 'bulk_woo_products isolates locked & Elementor errors' );
	test_assert_same( 'SKU-BULK-901', get_post_meta( 901, '_sku', true ), 'bulk_woo_products applied SKU' );
	test_assert_same( [ 'adidas' ], wp_get_object_terms( 901, 'product_brand', [ 'fields' => 'slugs' ] ), 'bulk_woo_products applied brand' );
	test_assert_same( 'خرید کفش رانینگ حرفه‌ای', $adapter->get_field( 901, 'title' ), 'bulk_woo_products applied SEO title' );
	test_assert_same( 'تصویر اصلی کفش آدیداس', get_post_meta( 951, '_wp_attachment_image_alt', true ), 'bulk_woo_products applied gallery ALT' );

	$rb_batch = $bulk_tool->handle( [ 'action' => 'rollback_batch', 'batch_id' => $batch_id ] );
	test_assert_true( ! is_wp_error( $rb_batch ) && (int) ( $rb_batch['reverted_count'] ?? 0 ) >= 4 && 0 === (int) ( $rb_batch['failed_count'] ?? 0 ), 'rollback_batch reverts all applied woo fields (meta + identifiers + copy + gallery_alts)' );
	test_assert_same( 'SKU-OLD-901', get_post_meta( 901, '_sku', true ), 'SKU reverted after batch rollback' );
	test_assert_same( '', (string) get_post_meta( 951, '_wp_attachment_image_alt', true ), 'gallery ALT reverted after batch rollback' );
	test_assert_same( 'خلاصه اولیه', $GLOBALS['wp_test_posts'][901]->post_excerpt, 'short_description reverted after batch rollback' );

	// =========================================================================
	// 7. uninstall.php OAuth options cleanup verification
	// =========================================================================
	$uninstall_src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
	test_assert_true( false !== strpos( $uninstall_src, "delete_option( 'wp_seo_mcp_oauth_clients' );" ), 'uninstall.php removes wp_seo_mcp_oauth_clients' );
	test_assert_true( false !== strpos( $uninstall_src, "delete_option( 'wp_seo_mcp_oauth_tokens' );" ), 'uninstall.php removes wp_seo_mcp_oauth_tokens' );
	test_assert_true( false !== strpos( $uninstall_src, "delete_option( 'wp_seo_mcp_oauth_refresh_tokens' );" ), 'uninstall.php removes wp_seo_mcp_oauth_refresh_tokens' );
}
