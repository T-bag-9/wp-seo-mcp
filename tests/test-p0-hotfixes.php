<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Admin\Settings_Page;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Client;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Llms_Runtime;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Diagnose_Page;
use WP_SEO_MCP\Tools\Tool_GSC_Opportunities;
use WP_SEO_MCP\Tools\Tool_Site_Health;

function run_p0_hotfixes_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'           => 1,
		'user_login'   => 'admin',
		'display_name' => 'Admin',
		'caps'         => [
			'edit_post'         => true,
			'edit_posts'        => true,
			'edit_others_posts' => true,
			'manage_options'    => true,
		],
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

	// =========================================================================
	// P0.1: Admin Settings_Page::render_page() renders settings-view.php cleanly
	//       with Admin_Preview_Renderer imported (no Fatal Error).
	// =========================================================================
	if ( ! function_exists( 'admin_url' ) ) {
		function admin_url( string $path = '' ): string {
			return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
		}
	}
	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( $key, $val = null, $url = '' ): string {
			if ( is_array( $key ) ) {
				$base = is_string( $val ) ? $val : '';
				return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . http_build_query( $key );
			}
			$base = is_string( $url ) ? $url : '';
			return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $val );
		}
	}
	if ( ! function_exists( 'wp_nonce_field' ) ) {
		function wp_nonce_field( string $action = '', string $name = '_wpnonce', bool $referer = true, bool $echo = true ): string {
			$html = '<input type="hidden" name="' . esc_attr( $name ) . '" value="test_nonce" />';
			if ( $echo ) {
				echo $html;
			}
			return $html;
		}
	}
	if ( ! function_exists( 'checked' ) ) {
		function checked( $checked, $current = true, bool $echo = true ): string {
			$res = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
			if ( $echo ) {
				echo $res;
			}
			return $res;
		}
	}
	if ( ! function_exists( 'selected' ) ) {
		function selected( $selected, $current = true, bool $echo = true ): string {
			$res = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
			if ( $echo ) {
				echo $res;
			}
			return $res;
		}
	}
	if ( ! function_exists( 'submit_button' ) ) {
		function submit_button( string $text = 'Save', string $type = 'primary', string $name = 'submit', bool $wrap = true ): void {
			echo '<button type="submit" name="' . esc_attr( $name ) . '">' . esc_html( $text ) . '</button>';
		}
	}
	if ( ! function_exists( 'get_users' ) ) {
		function get_users( array $args = [] ): array {
			return array_values( $GLOBALS['wp_test_users'] ?? [] );
		}
	}
	if ( ! function_exists( 'get_post_types' ) ) {
		function get_post_types( array $args = [], string $output = 'names' ): array {
			if ( 'objects' === $output ) {
				return [
					'post' => (object) [ 'name' => 'post', 'labels' => (object) [ 'name' => 'Posts' ] ],
					'page' => (object) [ 'name' => 'page', 'labels' => (object) [ 'name' => 'Pages' ] ],
				];
			}
			return [ 'post' => 'post', 'page' => 'page' ];
		}
	}
	if ( ! function_exists( 'get_edit_post_link' ) ) {
		function get_edit_post_link( int $id ): string {
			return 'https://example.com/wp-admin/post.php?post=' . $id . '&action=edit';
		}
	}

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_p0', [ 'read_only', 'meta_write' ] );
	$guard   = new Guard( $auth );
	$logger  = new Audit_Logger( $adapter, $auth );

	$GLOBALS['wp_test_posts'][1001] = new WP_Post(
		[
			'ID'          => 1001,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_name'   => 'admin-render-post',
			'post_title'  => 'تست رندر پیشخوان',
		]
	);
	$logger->record( 'update_seo_metadata', 1001, 'seo:title', 'عنوان قدیم', 'عنوان جدید سئو', Audit_Logger::STATUS_PENDING );

	$prev_get = $_GET;
	$_GET     = [ 'tab' => 'queue' ];
	$page     = new Settings_Page( $logger, $adapter );
	ob_start();
	$page->render_page();
	$queue_html = (string) ob_get_clean();
	$_GET       = $prev_get;

	test_assert_true( false !== strpos( $queue_html, 'wp-seo-mcp-serp-card' ), 'P0.1: settings-view.php renders SERP preview card via Admin_Preview_Renderer without Fatal Error' );
	test_assert_true( false !== strpos( $queue_html, 'wp-seo-mcp-diff-box' ), 'P0.1: settings-view.php renders Diff box via Admin_Preview_Renderer' );
	test_assert_true( false !== strpos( $queue_html, WP_SEO_MCP_VERSION ), 'P0.1: settings-view.php displays dynamic WP_SEO_MCP_VERSION' );

	// =========================================================================
	// P0.2 & P0.3: Real Cold-Boot Subprocess Test (NO spl_autoload_register!)
	//   - Verifies /llms.txt works on frontend without Tool_Site_Health loaded
	//   - Verifies save_post lazy_indexer indexes Elementor post without missing Elementor_V2_Service
	// =========================================================================
	test_assert_same( Llms_Runtime::OPTION_KEY, Tool_Site_Health::LLMS_OPTION_KEY, 'P0.2: Tool_Site_Health::LLMS_OPTION_KEY mirrors Llms_Runtime::OPTION_KEY' );

	$plugin_main = str_replace( '\\', '/', dirname( __DIR__ ) . '/wp-seo-mcp.php' );
	$probe_file  = sys_get_temp_dir() . '/wp_seo_mcp_cold_boot_' . getmypid() . '.php';
	$probe_code  = <<<'PHP'
<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['opts'] = [
	'wp_seo_mcp_db_version' => '2.4.0',
	'wp_seo_mcp_llms_txt'   => "# Cold Boot LLMS\n> OK",
	'wp_seo_mcp_settings'   => ['allowed_post_types' => ['post', 'page']],
];
$GLOBALS['actions'] = [];
$GLOBALS['meta']    = [];
$GLOBALS['posts']   = [];
class WP_Post {
	public int $ID = 0;
	public string $post_type = 'page';
	public string $post_status = 'publish';
	public string $post_title = '';
	public string $post_name = '';
	public string $post_content = '';
	public string $post_password = '';
	public string $post_modified_gmt = '2026-12-07 00:00:00';
}
class ColdWPDB {
	public string $prefix = 'wp_';
	public array $rows = [];
	public function prepare(string $q, ...$a): string { return $q; }
	public function get_row(string $q, string $o = 'OBJECT') { return null; }
	public function insert(string $t, array $d): int { $this->rows[$t][] = $d; return 1; }
	public function update(string $t, array $d, array $w): int { return 1; }
	public function delete(string $t, array $w): int { return 1; }
}
$GLOBALS['wpdb'] = new ColdWPDB();
function plugin_dir_path(string $f): string { return rtrim(dirname($f), '/\\') . '/'; }
function add_action(string $h, $cb, int $p = 10, int $a = 1): void { $GLOBALS['actions'][$h][] = $cb; }
function add_filter(string $h, $cb, int $p = 10, int $a = 1): void {}
function register_activation_hook(string $f, $cb): void {}
function is_admin(): bool { return false; }
function get_option(string $k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
function wp_parse_args($a, $d = []): array { return array_merge((array)$d, (array)$a); }
function home_url(string $p = '/'): string { return 'https://example.com/' . ltrim($p, '/'); }
function wp_parse_url(string $u, int $c = -1) { return parse_url($u, $c); }
function sanitize_key(string $k): string { return (string)preg_replace('/[^a-z0-9_\-]/', '', strtolower($k)); }
function untrailingslashit(string $s): string { return rtrim($s, '/\\'); }
function wp_is_post_autosave(int $id): bool { return false; }
function wp_is_post_revision(int $id): bool { return false; }
function get_post(int $id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta(int $id, string $k = '', bool $s = false) { return $GLOBALS['meta'][$id][$k] ?? ''; }
function maybe_unserialize($v) { return $v; }
function get_the_title($p): string { return is_object($p) ? $p->post_title : ''; }
function get_permalink($p): string { return 'https://example.com/' . (is_object($p) ? $p->post_name : 'x') . '/'; }
function wp_strip_all_tags(string $s): string { return trim(strip_tags($s)); }
function strip_shortcodes(string $s): string { return $s; }
function wp_json_encode($d, int $f = 0) { return json_encode($d, $f); }
function current_time(string $t): string { return '2026-12-07 12:00:00'; }

define('WP_SEO_MCP_TEST_MODE', true);
require_once '__PLUGIN_MAIN__';
\WP_SEO_MCP\bootstrap();

// A. Cold-boot /llms.txt check (Tool_Site_Health must NOT be loaded).
$llms = new \WP_SEO_MCP\Integrations\Llms_Runtime();
$res  = $llms->get_virtual_response('/llms.txt?v=1');
if (!is_array($res) || 200 !== ($res['status'] ?? 0) || false === strpos($res['body'] ?? '', 'Cold Boot LLMS')) {
	fwrite(STDERR, "LLMS_FAIL\n");
	exit(2);
}
if (class_exists('WP_SEO_MCP\\Tools\\Tool_Site_Health', false)) {
	fwrite(STDERR, "TOOL_LOADED_ON_FRONTEND\n");
	exit(3);
}

// B. Cold-boot save_post on Elementor post (must index without missing Elementor_V2_Service).
$p = new WP_Post();
$p->ID = 55;
$p->post_type = 'page';
$p->post_status = 'publish';
$p->post_title = 'Cold Elementor Page';
$p->post_name = 'cold-el';
$GLOBALS['posts'][55] = $p;
$GLOBALS['meta'][55]['_elementor_edit_mode'] = 'builder';
$GLOBALS['meta'][55]['_elementor_data'] = json_encode([
	[
		'id'       => 'eh1',
		'elType'   => 'e-heading',
		'settings' => ['title' => ['$$type' => 'string', 'value' => 'Atomic Cold Heading']],
	],
]);

foreach (($GLOBALS['actions']['save_post'] ?? []) as $cb) {
	$cb(55, $p);
}

$rows = $GLOBALS['wpdb']->rows['wp_seo_mcp_index'] ?? [];
if (1 !== count($rows) || 'elementor' !== ($rows[0]['editor_type'] ?? '')) {
	fwrite(STDERR, "INDEXER_FAIL\n");
	exit(4);
}
echo "COLD_BOOT_OK";
PHP;
	$probe_code = str_replace( '__PLUGIN_MAIN__', $plugin_main, $probe_code );
	file_put_contents( $probe_file, $probe_code );

	try {
		$cmd    = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $probe_file ) . ' 2>&1';
		$output = [];
		$code   = 0;
		exec( $cmd, $output, $code );
		$out_str = implode( "\n", $output );
		test_assert_same( 0, $code, 'P0.2+P0.3: Cold-boot subprocess (no autoloader) exits cleanly: ' . $out_str );
		test_assert_same( 'COLD_BOOT_OK', trim( $out_str ), 'P0.2+P0.3: Cold-boot /llms.txt and Elementor save_post lazy indexer both succeed' );
	} finally {
		@unlink( $probe_file );
	}

	// =========================================================================
	// P0.4: Content_Indexer::count_inbound_links() reads [{path, anchor}] objects
	// =========================================================================
	$indexer = new Content_Indexer( $guard, $adapter );
	$GLOBALS['wp_test_posts'][1010] = new WP_Post(
		[
			'ID'           => 1010,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'target-seo-page',
			'post_title'   => 'Target SEO Page',
			'post_content' => '<p>Target body content.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][1011] = new WP_Post(
		[
			'ID'           => 1011,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'source-one',
			'post_title'   => 'Source One',
			'post_content' => '<p>Link to <a href="https://example.com/target-seo-page/">target</a>.</p>',
		]
	);
	$GLOBALS['wp_test_posts'][1012] = new WP_Post(
		[
			'ID'           => 1012,
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_name'    => 'source-two',
			'post_title'   => 'Source Two',
			'post_content' => '<p>Another link <a href="/target-seo-page/">second</a>.</p>',
		]
	);
	$indexer->index_post( $GLOBALS['wp_test_posts'][1010], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][1011], true );
	$indexer->index_post( $GLOBALS['wp_test_posts'][1012], true );

	test_assert_same( 2, $indexer->count_inbound_links( 1010 ), 'P0.4: count_inbound_links() accurately counts inbound links from indexed {path, anchor} JSON objects' );

	// =========================================================================
	// P0.5: Tool_Diagnose_Page — CPT block + accurate ctr_percent + Elementor index
	// =========================================================================
	$store   = new GSC_Store();
	$dx_tool = new Tool_Diagnose_Page( $adapter, $guard, $indexer, $store );

	// 5a. Disallowed CPT (e.g. shop_order) must be blocked by Guard::validate_post_access().
	$GLOBALS['wp_test_posts'][1020] = new WP_Post(
		[
			'ID'          => 1020,
			'post_type'   => 'shop_order',
			'post_status' => 'publish',
			'post_title'  => 'Order #1020',
		]
	);
	test_assert_error_code( 'mcp_post_type_forbidden', $dx_tool->handle( [ 'post_id' => 1020 ] ), 'P0.5: diagnose_page enforces allowed_post_types and blocks shop_order' );

	// 5b. High-CTR page (10% CTR = 50 clicks / 500 impressions) must NOT trigger false gsc_low_ctr.
	$today = gmdate( 'Y-m-d', time() - ( 5 * 86400 ) );
	$GLOBALS['wpdb']->insert(
		$store->get_table_name(),
		[
			'metric_date'    => $today,
			'dimension_type' => 'page',
			'url_hash'       => md5( '/target-seo-page' ),
			'page_url'       => 'https://example.com/target-seo-page/',
			'post_id'        => 1010,
			'query_hash'     => '',
			'query_text'     => '',
			'clicks'         => 50,
			'impressions'    => 500,
			'ctr'            => 0.10,
			'position'       => 3.2,
			'synced_at'      => current_time( 'mysql' ),
		]
	);
	$dx_high_ctr = $dx_tool->handle( [ 'post_id' => 1010 ] );
	test_assert_same( 10.0, $dx_high_ctr['gsc']['ctr_percent'] ?? -1.0, 'P0.5: diagnose_page reads ctr_percent=10.0 accurately' );
	test_assert_same( 0.1, $dx_high_ctr['gsc']['ctr'] ?? -1.0, 'P0.5: diagnose_page reports ctr ratio=0.1 accurately' );
	$dx_codes = array_column( $dx_high_ctr['issues'] ?? [], 'code' );
	test_assert_true( ! in_array( 'gsc_low_ctr', $dx_codes, true ), 'P0.5: high CTR (10%) does NOT trigger false gsc_low_ctr' );
	test_assert_same( 2, $dx_high_ctr['links']['internal_inbound_count'] ?? -1, 'P0.5: diagnose_page receives accurate inbound count=2' );
	test_assert_true( ! in_array( 'orphan_page_zero_inbound', $dx_codes, true ), 'P0.5: page with 2 inbound links is NOT flagged as orphan' );
	test_assert_same( 'untrusted_external_data', $dx_high_ctr['content_trust'] ?? '', 'P0.5: diagnose_page includes content_trust' );

	// 5c. Low-CTR page (0.5% CTR = 1 click / 200 impressions) via page_query fallback MUST trigger gsc_low_ctr.
	$GLOBALS['wpdb']->insert(
		$store->get_table_name(),
		[
			'metric_date'    => $today,
			'dimension_type' => 'page_query',
			'url_hash'       => md5( '/source-one' ),
			'page_url'       => 'https://example.com/source-one/',
			'post_id'        => 1011,
			'query_hash'     => md5( 'seo query' ),
			'query_text'     => 'seo query',
			'clicks'         => 1,
			'impressions'    => 200,
			'ctr'            => 0.005,
			'position'       => 8.5,
			'synced_at'      => current_time( 'mysql' ),
		]
	);
	$dx_low_ctr = $dx_tool->handle( [ 'post_id' => 1011, 'include' => [ 'gsc' ] ] );
	$low_codes  = array_column( $dx_low_ctr['issues'] ?? [], 'code' );
	test_assert_same( 0.5, $dx_low_ctr['gsc']['ctr_percent'] ?? -1.0, 'P0.5: diagnose_page falls back to page_query and computes ctr_percent=0.5' );
	test_assert_true( in_array( 'gsc_low_ctr', $low_codes, true ), 'P0.5: low CTR (0.5%) triggers gsc_low_ctr' );

	// 5d. Elementor page with empty post_content must not emit false thin_content when unindexed.
	$GLOBALS['wp_test_posts'][1021] = new WP_Post(
		[
			'ID'           => 1021,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'el-landing',
			'post_title'   => 'Elementor Landing',
			'post_content' => '',
		]
	);
	update_post_meta( 1021, '_elementor_edit_mode', 'builder' );
	update_post_meta( 1021, '_elementor_data', '[{"id":"w1","elType":"widget","widgetType":"heading","settings":{"title":"Hero"}}]' );
	$dx_el       = $dx_tool->handle( [ 'post_id' => 1021, 'include' => [ 'content_dom', 'links' ] ] );
	$dx_el_codes = array_column( $dx_el['issues'] ?? [], 'code' );
	test_assert_same( 'elementor_unindexed', $dx_el['content_dom']['content_source'] ?? '', 'P0.5: unindexed Elementor page reports content_source=elementor_unindexed' );
	test_assert_true( ! in_array( 'thin_content', $dx_el_codes, true ), 'P0.5: unindexed Elementor page does NOT emit false thin_content' );

	// =========================================================================
	// P0.6: Tool_GSC_Opportunities::before_after() — private post guard + approved_at
	// =========================================================================
	$GLOBALS['wp_test_posts'][1030] = new WP_Post(
		[
			'ID'          => 1030,
			'post_type'   => 'post',
			'post_status' => 'private',
			'post_name'   => 'secret-before-after',
			'post_title'  => 'Secret Post',
		]
	);
	$priv_log_id = $logger->record( 'update_seo_metadata', 1030, 'seo:title', 'Old', 'New', Audit_Logger::STATUS_APPLIED );

	$mock_gsc = new class extends GSC_Client {
		public function is_configured(): bool {
			return true;
		}
		public function query_search_analytics( array $body, bool $use_cache = true ) {
			return [ [ 'clicks' => 20, 'impressions' => 200, 'ctr' => 0.1, 'position' => 4.0 ] ];
		}
	};
	$gsc_opp = new Tool_GSC_Opportunities( $mock_gsc, $logger, $store, $guard, $adapter, $indexer );

	test_assert_error_code( 'mcp_private_post_forbidden', $gsc_opp->handle( [ 'action' => 'before_after', 'log_id' => $priv_log_id ] ), 'P0.6: before_after(log_id) blocks private post' );
	test_assert_error_code( 'mcp_private_post_forbidden', $gsc_opp->handle( [ 'action' => 'before_after', 'post_id' => 1030 ] ), 'P0.6: before_after(post_id) blocks private post' );

	// Staged 40 days ago, approved 20 days ago -> before_after MUST use approved_at (20 days ago), not created_at!
	$created_40d  = gmdate( 'Y-m-d H:i:s', time() - ( 40 * 86400 ) );
	$approved_20d = gmdate( 'Y-m-d H:i:s', time() - ( 20 * 86400 ) );
	$expected_dt  = gmdate( 'Y-m-d', time() - ( 20 * 86400 ) );
	$GLOBALS['wpdb']->insert(
		$logger->get_table_name(),
		[
			'created_at'  => $created_40d,
			'approved_at' => $approved_20d,
			'user_id'     => 1,
			'tool_name'   => 'update_seo_metadata',
			'post_id'     => 1010,
			'field_key'   => 'seo:title',
			'old_value'   => 'Old',
			'new_value'   => 'Approved Title',
			'status'      => Audit_Logger::STATUS_APPLIED,
		]
	);
	$approved_log_id = (int) $GLOBALS['wpdb']->insert_id;

	$ba_approved = $gsc_opp->handle( [ 'action' => 'before_after', 'log_id' => $approved_log_id, 'window_days' => 14 ] );
	test_assert_same( 'ready', $ba_approved['status'] ?? '', 'P0.6: before_after returns ready using approved_at' );
	test_assert_same( $expected_dt, $ba_approved['change_date'] ?? '', 'P0.6: before_after uses approved_at instead of staged created_at' );

	// Report_Generator::build_change_impact_data() also respects approved_at.
	$gen     = new Report_Generator( $guard, $adapter, $logger, null, $indexer, null, $store );
	$ci_rep  = $gen->generate( 'change_impact', 'json', [ 'days' => 30, 'limit' => 50 ] );
	$ci_ids  = array_column( $ci_rep['data']['items'] ?? [], 'log_id' );
	test_assert_true( in_array( $approved_log_id, $ci_ids, true ), 'P0.6: Report_Generator includes item staged 40d ago when approved 20d ago inside 30d window' );
}
