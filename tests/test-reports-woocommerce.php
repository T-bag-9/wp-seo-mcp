<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Reports;
use WP_SEO_MCP\Tools\Tool_WooCommerce_SEO;

function run_reports_woocommerce_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_timezone']        = 'Asia/Tehran';
	$GLOBALS['wp_test_current_user_id'] = 1;
	$GLOBALS['wp_test_users'][1]        = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	$GLOBALS['wp_test_options']['blogname']             = 'فروشگاه و سایت نمونه';
	$GLOBALS['wp_test_options']['wp_seo_mcp_settings']  = [
		'enabled'             => true,
		'execution_mode'      => 'live_safe',
		'allowed_post_types'  => [ 'post', 'page' ],
		'allow_private_posts' => false,
	];

	// ------------------------------------------------------------------
	// 1. White-Label Branding validation & XSS / URL / color sanitization
	// ------------------------------------------------------------------
	$saved_brand = Report_Generator::save_branding(
		[
			'agency_name'          => '<script>alert(1)</script>آژانس سئو پارس',
			'client_name'          => 'مشتری "><img src=x onerror=alert(1)>',
			'agency_logo_url'      => 'https://cdn.example.com/logo.png',
			'accent_color'         => '#2A5C45',
			'footer_note'          => 'محرمانه — گزارش ماهانه',
			'hide_plugin_branding' => true,
		]
	);
	test_assert_same( 'آژانس سئو پارس', $saved_brand['agency_name'], 'save_branding strips script tag from agency_name' );
	test_assert_same( '#2a5c45', $saved_brand['accent_color'], 'save_branding normalizes valid hex color' );
	test_assert_same( 'https://cdn.example.com/logo.png', $saved_brand['agency_logo_url'], 'save_branding accepts https logo url' );
	test_assert_true( true === $saved_brand['hide_plugin_branding'], 'save_branding stores hide_plugin_branding=true' );

	// Reject invalid accent color and javascript: URL without overwriting valid ones
	$rejected_brand = Report_Generator::save_branding(
		[
			'accent_color'    => 'red;background:url(x)',
			'agency_logo_url' => 'javascript:alert(1)',
		]
	);
	test_assert_same( '#2a5c45', $rejected_brand['accent_color'], 'save_branding rejects invalid accent_color' );
	test_assert_same( 'https://cdn.example.com/logo.png', $rejected_brand['agency_logo_url'], 'save_branding rejects javascript: logo URL' );

	// ------------------------------------------------------------------
	// 2. Reports (JSON, HTML print/white-label, CSV BOM + Formula Injection)
	//    + Asia/Tehran timezone + GSC_Store page_query fallback + secret/private redaction
	// ------------------------------------------------------------------
	$GLOBALS['wp_test_posts'][301] = new WP_Post(
		[
			'ID'           => 301,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'راهنمای جامع سئو تکنیکال',
			'post_name'    => 'technical-seo-guide',
			'post_content' => '<p>محتوای کامل <a href="/orphan-target/">لینک</a></p>',
		]
	);
	$GLOBALS['wp_test_posts'][302] = new WP_Post(
		[
			'ID'           => 302,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => '=CMD|\'/C calc\'!A0',
			'post_name'    => 'orphan-page-formula',
			'post_content' => '<p>صفحه بدون لینک ورودی داخلی</p>',
		]
	);
	$GLOBALS['wp_test_posts'][303] = new WP_Post(
		[
			'ID'           => 303,
			'post_type'    => 'post',
			'post_status'  => 'private',
			'post_title'   => 'Private Secret Post',
			'post_name'    => 'private-secret',
			'post_content' => '<p>Private</p>',
		]
	);

	$adapter     = new Native_Adapter();
	$auth        = new Auth();
	$guard       = new Guard( $auth );
	$logger      = new Audit_Logger( $adapter, $auth );
	$indexer     = new Content_Indexer( $guard, $adapter );
	$link_engine = new Internal_Link_Engine( $indexer );
	$gsc_store   = new GSC_Store();

	// Index post 302 only (so 302 is an orphan with 0 inbound links and formula title)
	$indexer->index_post( $GLOBALS['wp_test_posts'][302] );

	// Seed Audit_Logger with an entry at 2026-10-01 01:00:00 (Asia/Tehran: local date MUST be 2026-10-01, NOT UTC 2026-09-30)
	// plus formula-injection values and a private post change that must be redacted.
	$log_id = $logger->record( 'update_seo_metadata', 301, 'seo:title', '=SUM(1,2)', '+1+1 عنوان جدید سئو', Audit_Logger::STATUS_APPLIED );
	$GLOBALS['wpdb']->update( $logger->get_table_name(), [ 'created_at' => '2026-10-01 01:00:00' ], [ 'id' => $log_id ] );

	$formula_log = $logger->record( 'update_seo_metadata', 301, 'seo:description', '-2', '@SUM(A1:A2) گزارش سئو', Audit_Logger::STATUS_APPLIED );
	$GLOBALS['wpdb']->update( $logger->get_table_name(), [ 'created_at' => '2026-10-02 10:00:00' ], [ 'id' => $formula_log ] );

	$priv_log = $logger->record( 'update_seo_metadata', 303, 'seo:title', 'TopSecretOld', 'TopSecretNew', Audit_Logger::STATUS_APPLIED );

	// Seed GSC_Store ONLY with page_query rows (NO 'page' rows) for before (2026-09-17..2026-09-30),
	// after (2026-10-01..2026-10-14), and recent period (around -10 days for executive_health).
	$recent_day = wp_date( 'Y-m-d', strtotime( '-10 days' ) );
	$seed_client = new class( $recent_day ) extends GSC_Client {
		private string $recent_day;
		public function __construct( string $recent_day ) {
			$this->recent_day = $recent_day;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			$start = $body['startDate'] ?? '';
			if ( '2026-09-17' === $start ) {
				return [
					[ 'keys' => [ '2026-09-20', 'https://example.com/technical-seo-guide/', 'سئو تکنیکال' ], 'clicks' => 25, 'impressions' => 500, 'ctr' => 0.05, 'position' => 6.0 ],
				];
			}
			if ( '2026-10-01' === $start ) {
				return [
					[ 'keys' => [ '2026-10-05', 'https://example.com/technical-seo-guide/', 'سئو تکنیکال' ], 'clicks' => 65, 'impressions' => 900, 'ctr' => 0.072, 'position' => 3.5 ],
				];
			}
			return [
				[ 'keys' => [ $this->recent_day, 'https://example.com/technical-seo-guide/', 'سئو تکنیکال' ], 'clicks' => 42, 'impressions' => 700, 'ctr' => 0.06, 'position' => 4.2 ],
			];
		}
	};

	$gsc_store->sync_date_range( $seed_client, '2026-09-17', '2026-09-30', 'page_query' );
	$gsc_store->sync_date_range( $seed_client, '2026-10-01', '2026-10-14', 'page_query' );
	$gsc_store->sync_date_range( $seed_client, $recent_day, $recent_day, 'page_query' );

	$generator = new Report_Generator( $guard, $adapter, $logger, null, $indexer, $link_engine, $gsc_store );
	$tool_rep  = new Tool_Reports( $guard, $generator );

	// 2a. executive_health JSON + HTML (White-Label hides plugin credit)
	$exec_json = $tool_rep->handle( [ 'action' => 'executive_health', 'format' => 'json', 'days' => 180 ] );
	test_assert_true( ! is_wp_error( $exec_json ), 'executive_health JSON succeeds' );
	test_assert_same( 'page_query_aggregated', $exec_json['data']['gsc_period_totals']['dimension_source'] ?? '', 'executive_health falls back to page_query aggregation' );
	test_assert_same( 1, $exec_json['data']['gsc_period_totals']['pages_count'] ?? 0, 'executive_health counts distinct pages across page_query' );
	test_assert_true( ! isset( $exec_json['data']['gsc_connection']['private_key'] ), 'executive_health never exposes private_key' );

	$exec_html = $tool_rep->handle( [ 'action' => 'executive_health', 'format' => 'html', 'days' => 180 ] );
	test_assert_true( ! is_wp_error( $exec_html ) && is_string( $exec_html['html'] ?? null ), 'executive_health HTML succeeds' );
	$html_str = (string) ( $exec_html['html'] ?? '' );
	test_assert_true( false !== strpos( $html_str, 'dir="rtl"' ), 'HTML report is RTL' );
	test_assert_true( false !== strpos( $html_str, '@media print' ), 'HTML report includes print styles' );
	test_assert_true( false !== strpos( $html_str, 'آژانس سئو پارس' ), 'HTML report renders agency_name' );
	test_assert_true( false === strpos( $html_str, '<script>alert(1)</script>' ), 'HTML report contains no raw <script>' );
	test_assert_true( false === strpos( $html_str, '<img src=x' ), 'HTML report escapes client_name XSS' );
	test_assert_true( false === strpos( $html_str, 'Generated by WP SEO MCP' ), 'hide_plugin_branding=true removes Generated by WP SEO MCP' );

	// Verify hide_plugin_branding=false restores footer credit
	Report_Generator::save_branding( [ 'hide_plugin_branding' => false ] );
	$exec_html_branded = $tool_rep->handle( [ 'action' => 'executive_health', 'format' => 'html', 'days' => 180 ] );
	test_assert_true( false !== strpos( (string) ( $exec_html_branded['html'] ?? '' ), 'Generated by WP SEO MCP' ), 'hide_plugin_branding=false includes plugin credit' );

	// 2b. change_impact: timezone Asia/Tehran + GSC delta from page_query + private redaction + CSV Formula Injection
	$ci_json = $tool_rep->handle( [ 'action' => 'change_impact', 'format' => 'json', 'days' => 180 ] );
	test_assert_true( ! is_wp_error( $ci_json ), 'change_impact JSON succeeds' );

	$items_by_id = [];
	foreach ( (array) ( $ci_json['data']['items'] ?? [] ) as $it ) {
		$items_by_id[ (int) $it['log_id'] ] = $it;
	}

	$tehran_item = $items_by_id[ $log_id ] ?? [];
	test_assert_same( '2026-10-01', $tehran_item['gsc_delta']['change_date'] ?? '', 'Asia/Tehran 01:00:00 resolves to local date 2026-10-01 (not UTC 2026-09-30)' );
	test_assert_same( 40, $tehran_item['gsc_delta']['clicks_delta'] ?? -1, 'gsc_delta clicks_delta=40 (65-25) computed from page_query' );
	test_assert_same( 400, $tehran_item['gsc_delta']['impressions_delta'] ?? -1, 'gsc_delta impressions_delta=400 (900-500) computed from page_query' );

	$priv_item = $items_by_id[ $priv_log ] ?? [];
	test_assert_same( '[redacted]', $priv_item['new_excerpt'] ?? '', 'private post log new_excerpt is redacted in report' );
	test_assert_same( '', $priv_item['url'] ?? 'bad', 'private post URL is omitted in report' );

	$ci_csv = $tool_rep->handle( [ 'action' => 'change_impact', 'format' => 'csv', 'days' => 180 ] );
	$csv_str = (string) ( $ci_csv['csv'] ?? '' );
	test_assert_true( 0 === strpos( $csv_str, "\xEF\xBB\xBF" ), 'CSV starts with UTF-8 BOM' );
	test_assert_true( false !== strpos( $csv_str, "\"'=SUM(1,2)\"" ), 'CSV neutralizes leading = formula' );
	test_assert_true( false !== strpos( $csv_str, "\"'+1+1 عنوان جدید سئو\"" ), 'CSV neutralizes leading + formula and keeps Persian intact' );
	test_assert_true( false !== strpos( $csv_str, "\"'-2\"" ), 'CSV neutralizes leading - formula' );
	test_assert_true( false !== strpos( $csv_str, "\"'@SUM(A1:A2) گزارش سئو\"" ), 'CSV neutralizes leading @ formula' );
	test_assert_same( "\"'\t=1\"", '"' . str_replace( '"', '""', Report_Generator::neutralize_csv_formula( "\t=1" ) ) . '"', 'neutralize_csv_formula guards tab prefix' );
	test_assert_same( 'گزارش سئو ۱۴۰۵', Report_Generator::neutralize_csv_formula( 'گزارش سئو ۱۴۰۵' ), 'neutralize_csv_formula preserves Persian text' );

	// 2c. internal_links report (JSON + CSV with formula-safe orphan title)
	$il_csv = $tool_rep->handle( [ 'action' => 'internal_links', 'format' => 'csv' ] );
	test_assert_true( ! is_wp_error( $il_csv ), 'internal_links CSV succeeds' );
	test_assert_true( false !== strpos( (string) ( $il_csv['csv'] ?? '' ), "\"'=CMD" ), 'internal_links CSV neutralizes formula-like post title' );

	// ------------------------------------------------------------------
	// 3. Tool_Reports scopes & capability enforcement
	// ------------------------------------------------------------------
	$auth->set_client_context( 'tok_ro', [ 'read_only' ] );
	$ro_read = $tool_rep->handle( [ 'action' => 'get_branding' ] );
	test_assert_true( ! is_wp_error( $ro_read ), 'read_only token can call get_branding' );
	$ro_rep = $tool_rep->handle( [ 'action' => 'executive_health' ] );
	test_assert_true( ! is_wp_error( $ro_rep ), 'read_only token can generate executive_health report' );
	$ro_upd = $tool_rep->handle( [ 'action' => 'update_branding', 'agency_name' => 'Hack' ] );
	test_assert_error_code( 'mcp_insufficient_scope', $ro_upd, 'read_only token blocked from update_branding' );

	$auth->set_client_context( 'tok_admin', [ 'read_only', 'technical_admin' ] );
	$GLOBALS['wp_test_options']['wp_seo_mcp_settings']['execution_mode'] = 'read_only';
	$ro_mode_upd = $tool_rep->handle( [ 'action' => 'update_branding', 'agency_name' => 'Blocked' ] );
	test_assert_error_code( 'mcp_read_only_mode', $ro_mode_upd, 'update_branding blocked when server execution_mode is read_only' );

	$GLOBALS['wp_test_options']['wp_seo_mcp_settings']['execution_mode'] = 'live_safe';
	$GLOBALS['wp_test_users'][1]->caps['manage_options'] = false;
	$no_cap_upd = $tool_rep->handle( [ 'action' => 'update_branding', 'agency_name' => 'NoCap' ] );
	test_assert_error_code( 'mcp_capability_denied', $no_cap_upd, 'update_branding requires manage_options capability' );

	$GLOBALS['wp_test_users'][1]->caps['manage_options'] = true;
	$ok_upd = $tool_rep->handle( [ 'action' => 'update_branding', 'agency_name' => 'آژانس تاییدشده' ] );
	test_assert_same( 'آژانس تاییدشده', $ok_upd['branding']['agency_name'] ?? '', 'technical_admin + live_safe + manage_options updates branding' );

	// ------------------------------------------------------------------
	// 4. WooCommerce SEO (inactive vs active, findings, categories, schema, security)
	// ------------------------------------------------------------------
	$wc_tool = new Tool_WooCommerce_SEO( $guard, $adapter );

	// Inactive WooCommerce (no 'product' post type registered and no WC_VERSION)
	$inactive_res = $wc_tool->handle( [ 'action' => 'audit_products' ] );
	test_assert_true( ! is_wp_error( $inactive_res ), 'audit_woocommerce_seo does not error when WC is inactive' );
	test_assert_same( false, $inactive_res['available'] ?? true, 'audit_woocommerce_seo returns available=false when WC is inactive' );

	// Activate 'product' posts
	$GLOBALS['wp_test_post_types'] = [ 'product' ];

	// Product 501: missing SEO meta, price, sku, featured image, thin description, outofstock & indexed
	$GLOBALS['wp_test_posts'][501] = new WP_Post(
		[
			'ID'           => 501,
			'post_type'    => 'product',
			'post_status'  => 'publish',
			'post_title'   => 'کفش ورزشی ناقص',
			'post_name'    => 'broken-shoes',
			'post_content' => '<p>متن کوتاه</p>',
			'post_excerpt' => '',
		]
	);
	$GLOBALS['wp_test_post_meta'][501] = [
		'_stock_status'          => 'outofstock',
		'_product_image_gallery' => '601',
	];
	// Attachment 601 missing ALT
	$GLOBALS['wp_test_posts'][601]     = new WP_Post( [ 'ID' => 601, 'post_type' => 'attachment', 'post_status' => 'inherit' ] );
	$GLOBALS['wp_test_post_meta'][601] = [ '_wp_attachment_image_alt' => '' ];

	// Product 502: healthy rich product (all core + SKU + GTIN + reviews)
	$GLOBALS['wp_test_posts'][502] = new WP_Post(
		[
			'ID'           => 502,
			'post_type'    => 'product',
			'post_status'  => 'publish',
			'post_title'   => 'هدفون بی‌سیم کامل',
			'post_name'    => 'complete-headphones',
			'post_content' => '<p>' . str_repeat( 'کلمه تخصصی بررسی کیفیت صدا و باتری محصول ', 20 ) . '</p>',
			'post_excerpt' => 'خلاصه حرفه‌ای محصول',
		]
	);
	$GLOBALS['wp_test_posts'][602]     = new WP_Post( [ 'ID' => 602, 'post_type' => 'attachment', 'post_status' => 'inherit' ] );
	$GLOBALS['wp_test_post_meta'][602] = [ '_wp_attachment_image_alt' => 'نمای روبرو هدفون' ];
	$GLOBALS['wp_test_post_meta'][502] = [
		'_price'                 => '2500000',
		'_sku'                   => 'SKU-502',
		'_stock_status'          => 'instock',
		'_thumbnail_id'          => 602,
		'_global_unique_id'      => '6260000000502',
		'_wc_review_count'       => 12,
		'_wp_seo_mcp_title'      => 'خرید هدفون بی‌سیم کامل با گارانتی',
		'_wp_seo_mcp_description'=> 'بررسی و خرید اینترنتی هدفون بی‌سیم با کیفیت بالا.',
	];

	// Restricted products: 503 private, 504 password-protected
	$GLOBALS['wp_test_posts'][503] = new WP_Post( [ 'ID' => 503, 'post_type' => 'product', 'post_status' => 'private', 'post_title' => 'محصول مخفی', 'post_name' => 'priv-prod' ] );
	$GLOBALS['wp_test_posts'][504] = new WP_Post( [ 'ID' => 504, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'محصول رمزدار', 'post_name' => 'pass-prod', 'post_password' => 'pw123' ] );

	$prod_audit = $wc_tool->handle( [ 'action' => 'audit_products', 'limit' => 20 ] );
	test_assert_true( ! is_wp_error( $prod_audit ) && true === ( $prod_audit['available'] ?? false ), 'audit_products succeeds when WC is active' );
	test_assert_same( 2, $prod_audit['summary']['scanned_products'] ?? 0, 'audit_products scans 2 published non-password products and excludes private/protected' );

	$prod_codes = array_column( $prod_audit['findings'], 'issue' );
	foreach ( [
		'missing_product_seo_meta',
		'missing_product_price',
		'missing_product_sku',
		'missing_product_featured_image',
		'product_images_missing_alt',
		'thin_product_description',
		'out_of_stock_product_indexed',
	] as $expected_type ) {
		test_assert_true( in_array( $expected_type, $prod_codes, true ), "audit_products detects {$expected_type}" );
	}

	// Single product security checks
	test_assert_error_code( 'mcp_private_post_forbidden', $wc_tool->handle( [ 'action' => 'audit_products', 'product_id' => 503 ] ), 'blocks private product' );
	test_assert_error_code( 'mcp_post_protected', $wc_tool->handle( [ 'action' => 'audit_products', 'product_id' => 504 ] ), 'blocks password-protected product' );

	// Product categories audit
	$GLOBALS['wp_test_terms'][701] = new WP_Term(
		[
			'term_id'     => 701,
			'name'        => 'گجت‌های هوشمند',
			'slug'        => 'smart-gadgets',
			'taxonomy'    => 'product_cat',
			'description' => '',
			'count'       => 0,
		]
	);
	$cat_audit = $wc_tool->handle( [ 'action' => 'audit_product_categories', 'limit' => 20 ] );
	test_assert_true( ! is_wp_error( $cat_audit ), 'audit_product_categories succeeds' );
	$cat_codes = array_column( $cat_audit['findings'], 'issue' );
	foreach ( [
		'empty_product_category',
		'missing_product_category_description',
		'missing_product_category_seo_meta',
		'missing_product_category_image',
	] as $expected_cat_type ) {
		test_assert_true( in_array( $expected_cat_type, $cat_codes, true ), "audit_product_categories detects {$expected_cat_type}" );
	}

	// Schema readiness: 2 public products (501 missing price/image, 502 complete) => core_readiness_pct = 50.0%
	$schema_res = $wc_tool->handle( [ 'action' => 'schema_readiness', 'limit' => 20 ] );
	test_assert_true( ! is_wp_error( $schema_res ), 'schema_readiness succeeds' );
	test_assert_same( 2, $schema_res['scanned_products'] ?? 0, 'schema_readiness scans 2 public products' );
	test_assert_same( 1, $schema_res['core_ready_products'] ?? -1, 'schema_readiness finds 1 core-ready product' );
	test_assert_same( 50.0, $schema_res['core_readiness_pct'] ?? -1.0, 'schema_readiness core_readiness_pct = 50.0' );
	test_assert_same( 50.0, $schema_res['signal_percentages']['has_price_pct'] ?? -1.0, 'has_price_pct = 50.0' );
	test_assert_same( 100.0, $schema_res['signal_percentages']['has_stock_pct'] ?? -1.0, 'has_stock_pct = 100.0' );
	test_assert_same( 50.0, $schema_res['signal_percentages']['has_gtin_pct'] ?? -1.0, 'has_gtin_pct = 50.0' );
	test_assert_same( 50.0, $schema_res['signal_percentages']['has_reviews_pct'] ?? -1.0, 'has_reviews_pct = 50.0' );
}
