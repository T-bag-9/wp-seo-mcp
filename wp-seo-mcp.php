<?php
/**
 * Plugin Name: WP SEO MCP
 * Description: Standalone Model Context Protocol (MCP) server for AI-assisted WordPress SEO auditing and safe metadata management.
 * Version:     5.5.0
 * Author:      Custom Developer
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * License:     GPL-2.0-or-later
 * Text Domain: wp-seo-mcp
 */

declare(strict_types=1);

namespace WP_SEO_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WP_SEO_MCP_VERSION', '5.5.0' );
define( 'WP_SEO_MCP_MIN_PHP', '8.1.0' );
define( 'WP_SEO_MCP_DB_VERSION', '2.4.0' );
define( 'WP_SEO_MCP_FILE', __FILE__ );
define( 'WP_SEO_MCP_DIR', plugin_dir_path( __FILE__ ) );
define( 'WP_SEO_MCP_OPTION_KEY', 'wp_seo_mcp_settings' );
define( 'WP_SEO_MCP_RETENTION_CRON_HOOK', 'wp_seo_mcp_daily_retention' );
define( 'WP_SEO_MCP_WATCHDOG_CRON_HOOK', 'wp_seo_mcp_daily_watchdog' );
define( 'WP_SEO_MCP_MULTISITE_POLICY', 'per_site_only' );

/**
 * تنظیمات پیش‌فرض افزونه (حالت امن Read-Only و غیرفعال در شروع).
 */
function get_default_settings(): array {
	return [
		'enabled'               => false,
		'token_hash'            => '',
		'api_tokens'            => [],
		'bound_user_id'         => 0,
		'execution_mode'        => 'read_only', // read_only | staging | live_safe
		'allowed_post_types'    => [ 'post', 'page' ],
		'allow_private_posts'   => false,
		'protect_page_builders' => true,
		'trust_proxy_headers'   => false,
		'rate_limit_per_min'    => 60,
		'log_retention_days'    => 90,
		'allowed_cors_origins'        => [],
		'tool_profile'                => 'full',
		'allowed_tools'               => [],
		'disabled_tools'              => [],
		'enable_ai_markdown_delivery' => false,
		'enable_ai_bot_telemetry'     => false,
		'enable_indexnow'             => false,
		'indexnow_key'                => '',
		'enable_performance_module'           => false,
		'enable_zero_result_search_telemetry' => false,
		'enable_scheduled_dual_watchdog'      => false,
		'ui_mode'                     => 'simple', // simple | developer
		'wizard_completed'            => false,
		'allowed_custom_meta_keys'    => [],
	];
}

/**
 * دریافت تنظیمات فعلی ترکیب‌شده با مقادیر پیش‌فرض.
 */
function get_settings(): array {
	$saved = get_option( WP_SEO_MCP_OPTION_KEY, [] );
	if ( ! is_array( $saved ) ) {
		$saved = [];
	}

	return wp_parse_args( $saved, get_default_settings() );
}

/**
 * بررسی سازگاری نسخه PHP با حداقل نسخه رسمی افزونه (PHP 8.1+).
 */
function is_php_version_supported( ?string $php_version = null ): bool {
	if ( null !== $php_version ) {
		return version_compare( $php_version, WP_SEO_MCP_MIN_PHP, '>=' );
	}
	if ( defined( 'WP_SEO_MCP_TEST_MODE' ) && WP_SEO_MCP_TEST_MODE ) {
		if ( isset( $GLOBALS['wp_test_php_version'] ) && is_string( $GLOBALS['wp_test_php_version'] ) && '' !== $GLOBALS['wp_test_php_version'] ) {
			return version_compare( $GLOBALS['wp_test_php_version'], WP_SEO_MCP_MIN_PHP, '>=' );
		}
		return true;
	}
	return version_compare( PHP_VERSION, WP_SEO_MCP_MIN_PHP, '>=' );
}

/**
 * نمایش هشدار مدیریتی هنگام اجرای افزونه روی نسخه PHP پایین‌تر از 8.1.
 */
function render_php_version_notice(): void {
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$active_php = ( defined( 'WP_SEO_MCP_TEST_MODE' ) && WP_SEO_MCP_TEST_MODE && isset( $GLOBALS['wp_test_php_version'] ) && is_string( $GLOBALS['wp_test_php_version'] ) && '' !== $GLOBALS['wp_test_php_version'] )
		? $GLOBALS['wp_test_php_version']
		: PHP_VERSION;
	printf(
		'<div class="notice notice-error"><p><strong>WP SEO MCP</strong> requires PHP <strong>%s</strong> or higher. Your server is running PHP <strong>%s</strong>. The plugin has paused initialization to prevent runtime errors.</p></div>',
		esc_html( WP_SEO_MCP_MIN_PHP ),
		esc_html( $active_php )
	);
}

/**
 * بررسی اینکه آیا افزونه در حالت Multisite به‌صورت Network-Wide فعال شده است یا خیر.
 * سیاست رسمی WP SEO MCP: فعال‌سازی فقط به‌صورت مجزا برای هر سایت (per_site_only) مجاز است.
 */
function is_plugin_network_activated(): bool {
	if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
		return false;
	}

	$basename = function_exists( 'plugin_basename' ) ? plugin_basename( WP_SEO_MCP_FILE ) : 'wp-seo-mcp/wp-seo-mcp.php';

	if ( function_exists( 'is_plugin_active_for_network' ) ) {
		return (bool) is_plugin_active_for_network( $basename );
	}

	if ( function_exists( 'get_site_option' ) ) {
		$network_plugins = get_site_option( 'active_sitewide_plugins', [] );
		return is_array( $network_plugins ) && isset( $network_plugins[ $basename ] );
	}

	return false;
}

/**
 * نمایش هشدار مدیریتی هنگام فعال‌سازی اشتباه Network-Wide در WordPress Multisite.
 */
function render_multisite_policy_notice(): void {
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_network_plugins' ) && ! current_user_can( 'manage_options' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>WP SEO MCP</strong> does not support Network Activation on WordPress Multisite. Please deactivate it in Network Admin and activate it individually on each site to preserve per-site OAuth, GSC, and database table isolation.</p></div>';
}

/**
 * هوک فعال‌سازی: ایجاد جدول لاگ/Rollback و ذخیره تنظیمات اولیه.
 */
function activate_plugin( bool $network_wide = false ): void {
	if ( ! is_php_version_supported() ) {
		if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
			deactivate_plugins( plugin_basename( __FILE__ ) );
		}
		if ( function_exists( 'wp_die' ) && ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) || ! WP_SEO_MCP_TEST_MODE ) ) {
			wp_die(
				sprintf(
					'WP SEO MCP requires PHP %s or higher (detected: %s).',
					esc_html( WP_SEO_MCP_MIN_PHP ),
					esc_html( PHP_VERSION )
				),
				'Plugin Activation Error',
				[ 'back_link' => true ]
			);
		}
		return;
	}

	if ( $network_wide && function_exists( 'is_multisite' ) && is_multisite() ) {
		if ( function_exists( 'deactivate_plugins' ) && function_exists( 'plugin_basename' ) ) {
			deactivate_plugins( plugin_basename( __FILE__ ), true, true );
		}
		if ( function_exists( 'wp_die' ) && ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) || ! WP_SEO_MCP_TEST_MODE ) ) {
			wp_die(
				'WP SEO MCP must be activated per-site rather than Network Activated on WordPress Multisite to preserve tenant isolation for OAuth credentials, GSC service accounts, and per-site SEO tables.',
				'Network Activation Not Supported',
				[ 'back_link' => true ]
			);
		}
		return;
	}

	global $wpdb;

	$table_name      = $wpdb->prefix . 'seo_mcp_logs';
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	client_id varchar(64) NOT NULL DEFAULT '',
	tool_name varchar(100) NOT NULL,
	post_id bigint(20) unsigned NOT NULL DEFAULT 0,
	field_key varchar(191) NOT NULL DEFAULT '',
	old_value longtext NULL,
	new_value longtext NULL,
	risk_level varchar(16) NOT NULL DEFAULT 'medium',
	snapshot_hash varchar(64) NOT NULL DEFAULT '',
	status varchar(20) NOT NULL DEFAULT 'pending',
	batch_id varchar(64) NOT NULL DEFAULT '',
	idempotency_key varchar(64) NOT NULL DEFAULT '',
	approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
	approved_at datetime NULL DEFAULT NULL,
	expires_at datetime NULL DEFAULT NULL,
	locked_at datetime NULL DEFAULT NULL,
	PRIMARY KEY  (id),
	KEY post_id (post_id),
	KEY status (status),
	KEY batch_id (batch_id),
	KEY idempotency_key (idempotency_key),
	KEY created_at (created_at),
	KEY expires_at (expires_at),
	KEY locked_at (locked_at)
) {$charset_collate};";

	if ( ! function_exists( 'dbDelta' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	}
	dbDelta( $sql );

	$index_table = $wpdb->prefix . 'seo_mcp_index';
	$index_sql   = "CREATE TABLE {$index_table} (
	post_id bigint(20) unsigned NOT NULL,
	post_type varchar(32) NOT NULL DEFAULT 'post',
	editor_type varchar(16) NOT NULL DEFAULT 'classic',
	url_path varchar(255) NOT NULL DEFAULT '',
	title varchar(255) NOT NULL DEFAULT '',
	focus_keyword varchar(255) NOT NULL DEFAULT '',
	headings_text longtext NULL,
	tokens_json longtext NULL,
	outbound_links_json longtext NULL,
	word_count int(11) unsigned NOT NULL DEFAULT 0,
	is_noindex tinyint(1) NOT NULL DEFAULT 0,
	click_depth smallint(6) NOT NULL DEFAULT -1,
	inbound_count int(11) unsigned NOT NULL DEFAULT 0,
	canonical_state varchar(24) NOT NULL DEFAULT 'self',
	canonical_target varchar(255) NOT NULL DEFAULT '',
	redirect_hops tinyint(3) unsigned NOT NULL DEFAULT 0,
	in_sitemap tinyint(1) NOT NULL DEFAULT 1,
	content_hash varchar(64) NOT NULL DEFAULT '',
	indexed_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY  (post_id),
	KEY post_type (post_type),
	KEY url_path (url_path(191)),
	KEY is_noindex (is_noindex),
	KEY click_depth (click_depth),
	KEY canonical_state (canonical_state),
	KEY redirect_hops (redirect_hops)
) {$charset_collate};";
	dbDelta( $index_sql );

	$jobs_table = $wpdb->prefix . 'seo_mcp_jobs';
	$jobs_sql   = "CREATE TABLE {$jobs_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	batch_id varchar(64) NOT NULL DEFAULT '',
	job_type varchar(40) NOT NULL DEFAULT '',
	status varchar(20) NOT NULL DEFAULT 'queued',
	idempotency_key varchar(64) NOT NULL DEFAULT '',
	client_id varchar(64) NOT NULL DEFAULT '',
	user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	total_items int(11) unsigned NOT NULL DEFAULT 0,
	processed_items int(11) unsigned NOT NULL DEFAULT 0,
	succeeded_items int(11) unsigned NOT NULL DEFAULT 0,
	failed_items int(11) unsigned NOT NULL DEFAULT 0,
	skipped_items int(11) unsigned NOT NULL DEFAULT 0,
	dry_run tinyint(1) NOT NULL DEFAULT 0,
	items_json longtext NULL,
	results_json longtext NULL,
	created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
	updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY  (id),
	UNIQUE KEY batch_id (batch_id),
	KEY status (status),
	KEY idempotency_key (idempotency_key),
	KEY created_at (created_at)
) {$charset_collate};";
	dbDelta( $jobs_sql );

	$prev_db_ver = (string) get_option( 'wp_seo_mcp_db_version', '' );
	$gsc_table   = $wpdb->prefix . 'seo_mcp_gsc_metrics';

	// dbDelta() does not drop/replace an existing UNIQUE KEY of the same name; drop legacy 4-column metric_unique before upgrading to DB 2.3.0.
	if ( '' !== $prev_db_ver && version_compare( $prev_db_ver, '2.3.0', '<' ) ) {
		$existing_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $gsc_table ) );
		if ( $existing_table === $gsc_table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$idx_rows = $wpdb->get_results( "SHOW INDEX FROM {$gsc_table} WHERE Key_name = 'metric_unique'", defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			if ( is_array( $idx_rows ) && ! empty( $idx_rows ) ) {
				$idx_cols = array_map( static fn( array $r ): string => (string) ( $r['Column_name'] ?? '' ), $idx_rows );
				if ( ! in_array( 'search_scope', $idx_cols, true ) ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wpdb->query( "ALTER TABLE {$gsc_table} DROP INDEX metric_unique" );
				}
			}
		}
	}

	$gsc_sql   = "CREATE TABLE {$gsc_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	metric_date date NOT NULL,
	dimension_type varchar(16) NOT NULL DEFAULT 'page_query',
	search_scope varchar(16) NOT NULL DEFAULT 'web',
	url_hash char(32) NOT NULL DEFAULT '',
	page_url varchar(500) NOT NULL DEFAULT '',
	post_id bigint(20) unsigned NOT NULL DEFAULT 0,
	query_hash char(32) NOT NULL DEFAULT '',
	query_text varchar(255) NOT NULL DEFAULT '',
	clicks int(11) unsigned NOT NULL DEFAULT 0,
	impressions int(11) unsigned NOT NULL DEFAULT 0,
	ctr decimal(8,6) NOT NULL DEFAULT 0,
	position decimal(8,3) NOT NULL DEFAULT 0,
	synced_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY  (id),
	UNIQUE KEY metric_unique (metric_date,dimension_type,search_scope,url_hash,query_hash),
	KEY post_id (post_id),
	KEY metric_date (metric_date),
	KEY search_scope (search_scope)
) {$charset_collate};";
	dbDelta( $gsc_sql );

	$bot_hits_table = $wpdb->prefix . 'seo_mcp_bot_hits';
	$bot_hits_sql   = "CREATE TABLE {$bot_hits_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	hit_date date NOT NULL,
	post_id bigint(20) unsigned NOT NULL DEFAULT 0,
	bot_family varchar(48) NOT NULL DEFAULT '',
	hit_type varchar(16) NOT NULL DEFAULT 'crawler',
	hits int(11) unsigned NOT NULL DEFAULT 1,
	PRIMARY KEY  (id),
	UNIQUE KEY daily_bot_post (hit_date,post_id,bot_family,hit_type),
	KEY hit_date (hit_date),
	KEY bot_family (bot_family),
	KEY post_id (post_id)
) {$charset_collate};";
	dbDelta( $bot_hits_sql );

	$snapshots_table = $wpdb->prefix . 'seo_mcp_snapshots';
	$snapshots_sql   = "CREATE TABLE {$snapshots_table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	snapshot_type varchar(32) NOT NULL DEFAULT '',
	target_key varchar(191) NOT NULL DEFAULT '',
	post_id bigint(20) unsigned NOT NULL DEFAULT 0,
	captured_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
	payload_json longtext NULL,
	PRIMARY KEY  (id),
	KEY type_target_time (snapshot_type,target_key,captured_at),
	KEY captured_at (captured_at),
	KEY post_id (post_id)
) {$charset_collate};";
	dbDelta( $snapshots_sql );

	if ( '' !== $prev_db_ver && version_compare( $prev_db_ver, '2.4.0', '<' ) ) {
		require_once WP_SEO_MCP_DIR . 'includes/integrations/class-snapshot-store.php';
		( new Integrations\Snapshot_Store() )->migrate_legacy_options();
	}

	update_option( 'wp_seo_mcp_db_version', WP_SEO_MCP_DB_VERSION, true );
	delete_option( 'wp_seo_mcp_lock_timestamps' );

	if ( false === get_option( WP_SEO_MCP_OPTION_KEY ) ) {
		add_option( WP_SEO_MCP_OPTION_KEY, get_default_settings(), '', false );
	}

	$flush_oauth_rewrites = static function (): void {
		require_once WP_SEO_MCP_DIR . 'includes/security/class-oauth-server.php';
		( new Security\OAuth_Server() )->register_rewrite_rules();
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
	};

	if ( ! function_exists( 'did_action' ) || did_action( 'init' ) ) {
		$flush_oauth_rewrites();
	} else {
		add_action( 'init', $flush_oauth_rewrites, 99 );
	}

	schedule_retention_cron();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate_plugin' );

/**
 * زمان‌بندی کرون روزانه سبک برای هرس خودکار داده‌های قدیمی.
 */
function schedule_retention_cron(): void {
	if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) ) {
		if ( ! wp_next_scheduled( WP_SEO_MCP_RETENTION_CRON_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', WP_SEO_MCP_RETENTION_CRON_HOOK );
		}
	}
}

/**
 * زمان‌بندی یا لغو کرون روزانه پایش دوگانه (Watchdog).
 */
function schedule_watchdog_cron( ?bool $enabled = null ): void {
	if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
		return;
	}
	if ( null === $enabled ) {
		$settings = get_settings();
		$enabled  = ! empty( $settings['enable_scheduled_dual_watchdog'] );
	}
	if ( $enabled ) {
		if ( ! wp_next_scheduled( WP_SEO_MCP_WATCHDOG_CRON_HOOK ) ) {
			wp_schedule_event( time() + 7200, 'daily', WP_SEO_MCP_WATCHDOG_CRON_HOOK );
		}
	} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( WP_SEO_MCP_WATCHDOG_CRON_HOOK );
	}
}

/**
 * اجرای روزانه پایش دوگانه (SEO + Performance) تحت Atomic_Lock و بدون بارگذاری غیرضروری در فرانت‌اند.
 *
 * @return array<string, mixed>
 */
function run_scheduled_dual_watchdog(): array {
	$settings = get_settings();
	if ( empty( $settings['enable_scheduled_dual_watchdog'] ) ) {
		return [
			'executed' => false,
			'reason'   => 'disabled',
		];
	}

	load_mcp_dependencies();

	$lock_token = Security\Atomic_Lock::acquire( '_wp_seo_mcp_lock_daily_watchdog', 60, 0 );
	if ( null === $lock_token ) {
		return [
			'executed' => false,
			'reason'   => 'lock_busy',
		];
	}

	try {
		$runtime            = boot_mcp_runtime();
		$guard              = $runtime['guard'];
		$logger             = $runtime['logger'];
		$gsc_store          = new Integrations\GSC_Store();
		$snapshots          = new Integrations\Snapshot_Store();
		$webhook_dispatcher = new Integrations\Webhook_Dispatcher();

		$perf_tool = new Tools\Tool_Performance_Health( $guard, null, null, $snapshots, $logger, $gsc_store, $webhook_dispatcher );
		$perf_tool->handle(
			[
				'action'          => 'full_summary',
				'record_snapshot' => true,
			]
		);

		$correlator = new Performance\Perf_Watchdog_Correlator( $logger, $snapshots, $gsc_store, $webhook_dispatcher );
		$watchdog   = $correlator->run_dual_watchdog( [ 'dispatch_webhook' => true ] );

		return [
			'executed' => true,
			'watchdog' => $watchdog,
		];
	} finally {
		Security\Atomic_Lock::release( '_wp_seo_mcp_lock_daily_watchdog', $lock_token );
	}
}

/**
 * هوک غیرفعال‌سازی: پاکسازی تمام کرون‌های زمان‌بندی‌شده افزونه (تک‌سایته یا روی تمام زیرسایت‌ها).
 */
function deactivate_plugin( bool $network_wide = false ): void {
	$clear_hooks = static function (): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( WP_SEO_MCP_RETENTION_CRON_HOOK );
			wp_clear_scheduled_hook( WP_SEO_MCP_WATCHDOG_CRON_HOOK );
			wp_clear_scheduled_hook( 'wp_seo_mcp_process_webhook_outbox' );
		}
	};

	if (
		$network_wide
		&& function_exists( 'is_multisite' ) && is_multisite()
		&& function_exists( 'get_sites' )
		&& function_exists( 'switch_to_blog' )
		&& function_exists( 'restore_current_blog' )
	) {
		$site_ids = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
		if ( is_array( $site_ids ) ) {
			foreach ( $site_ids as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				try {
					$clear_hooks();
				} finally {
					restore_current_blog();
				}
			}
			return;
		}
	}

	$clear_hooks();
}
if ( function_exists( 'register_deactivation_hook' ) ) {
	register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate_plugin' );
}

/**
 * اجرای روزانه هرس خودکار لاگ‌ها، GSC، توکن‌های منقضی OAuth، بازدید ربات‌های AI و Jobهای قدیمی.
 *
 * @return array<string, int|bool>
 */
function run_daily_retention(): array {
	$lock_key   = '_wp_seo_mcp_lock_daily_retention';
	$lock_token = Security\Atomic_Lock::acquire( $lock_key, 60, 0 );
	if ( null === $lock_token ) {
		return [ 'skipped_locked' => true ];
	}

	try {
		load_mcp_dependencies();

		$settings = get_settings();
		$log_days = max( 1, min( 365, (int) ( $settings['log_retention_days'] ?? 90 ) ) );
		$adapter  = Adapters\Native_Adapter::detect_active_adapter();
		$auth     = new Security\Auth();
		$guard    = new Security\Guard( $auth );
		$logger   = new Security\Audit_Logger( $adapter, $auth );

		$pruned_logs      = $logger->prune_old_logs( $log_days );
		$pruned_gsc       = ( new Integrations\GSC_Store() )->prune_old_metrics( 180 );
		$oauth_pruned     = Security\OAuth_Server::prune_expired_tokens();
		$pruned_bots      = ( new Integrations\AI_Bot_Telemetry() )->purge_old_hits( 90 );
		$pruned_zrs       = ( new Integrations\Zero_Result_Search_Telemetry() )->prune_old( 90 );
		$pruned_jobs      = ( new Integrations\Bulk_Job_Runner( $guard, $adapter, $logger, $auth ) )->prune_old_jobs( 30 );
		$pruned_snapshots = ( new Integrations\Snapshot_Store() )->prune_old( 90, 30 );

		return [
			'skipped_locked'             => false,
			'pruned_logs'                => $pruned_logs,
			'pruned_gsc'                 => $pruned_gsc,
			'pruned_oauth_access'        => (int) ( $oauth_pruned['pruned_access'] ?? 0 ),
			'pruned_oauth_refresh'       => (int) ( $oauth_pruned['pruned_refresh'] ?? 0 ),
			'pruned_bot_hits'            => $pruned_bots,
			'pruned_zero_result_searches' => $pruned_zrs,
			'pruned_jobs'                => $pruned_jobs,
			'pruned_snapshots'           => $pruned_snapshots,
		];
	} finally {
		Security\Atomic_Lock::release( $lock_key, $lock_token );
	}
}

/**
 * ارتقای خودکار ساختار دیتابیس هنگام به‌روزرسانی افزونه با قفل اتمیک مالک‌محور (جلوگیری از اجرای هم‌زمان dbDelta).
 */
function maybe_upgrade_db(): void {
	if ( get_option( 'wp_seo_mcp_db_version' ) === WP_SEO_MCP_DB_VERSION ) {
		return;
	}

	$lock_key   = '_wp_seo_mcp_lock_db_upgrade';
	$lock_token = Security\Atomic_Lock::acquire( $lock_key, 30, 0 );
	if ( null === $lock_token ) {
		return;
	}

	try {
		Security\Atomic_Lock::flush_option_cache( 'wp_seo_mcp_db_version' );
		if ( get_option( 'wp_seo_mcp_db_version' ) !== WP_SEO_MCP_DB_VERSION ) {
			activate_plugin();
		}
	} finally {
		Security\Atomic_Lock::release( $lock_key, $lock_token );
	}
}

// بارگذاری کلاس‌های سبک مورد نیاز فرانت‌اند (قفل اتمیک، تشخیص آداپتور، نرمال‌سازی مسیر، اسکیما و llms.txt).
require_once WP_SEO_MCP_DIR . 'includes/security/class-atomic-lock.php';
require_once WP_SEO_MCP_DIR . 'includes/helpers/class-path-normalizer.php';
require_once WP_SEO_MCP_DIR . 'includes/adapters/interface-seo-adapter.php';
require_once WP_SEO_MCP_DIR . 'includes/adapters/class-yoast-adapter.php';
require_once WP_SEO_MCP_DIR . 'includes/adapters/class-rankmath-adapter.php';
require_once WP_SEO_MCP_DIR . 'includes/adapters/class-seopress-adapter.php';
require_once WP_SEO_MCP_DIR . 'includes/adapters/class-aioseo-adapter.php';
require_once WP_SEO_MCP_DIR . 'includes/adapters/class-native-adapter.php';
require_once WP_SEO_MCP_DIR . 'includes/integrations/class-schema-runtime.php';
require_once WP_SEO_MCP_DIR . 'includes/integrations/class-llms-runtime.php';
require_once WP_SEO_MCP_DIR . 'includes/integrations/class-ai-crawler-governance.php';
require_once WP_SEO_MCP_DIR . 'includes/integrations/class-ai-bot-telemetry.php';
require_once WP_SEO_MCP_DIR . 'includes/integrations/class-zero-result-search-telemetry.php';
require_once WP_SEO_MCP_DIR . 'includes/integrations/class-indexnow-client.php';

/**
 * بارگذاری تنبل کلاس‌های امنیت، پروتکل MCP، آداپتورهای ریدایرکت، سرویس‌ها و ابزارها.
 */
function load_mcp_dependencies(): void {
	static $loaded = false;
	if ( $loaded ) {
		return;
	}
	$loaded = true;

	require_once WP_SEO_MCP_DIR . 'includes/helpers/class-elementor-dom-helper.php';
	require_once WP_SEO_MCP_DIR . 'includes/helpers/class-main-content-extractor.php';
	require_once WP_SEO_MCP_DIR . 'includes/helpers/class-content-quality-analyzer.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/interface-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-mutation-bus.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-meta-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-controls-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-elementor-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-gutenberg-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-classic-html-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-post-core-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-custom-text-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-schema-site-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-link-redirect-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-woocommerce-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-performance-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-auth.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-oauth-server.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-guard.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-secret-vault.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-policy-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-license-manager.php';
	require_once WP_SEO_MCP_DIR . 'includes/adapters/interface-redirect-adapter.php';
	require_once WP_SEO_MCP_DIR . 'includes/adapters/class-rankmath-redirect-adapter.php';
	require_once WP_SEO_MCP_DIR . 'includes/adapters/class-redirection-plugin-adapter.php';
	require_once WP_SEO_MCP_DIR . 'includes/adapters/class-yoast-redirect-adapter.php';
	require_once WP_SEO_MCP_DIR . 'includes/adapters/class-null-redirect-adapter.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-audit-logger.php';
	require_once WP_SEO_MCP_DIR . 'includes/mcp/class-tool-registry.php';
	require_once WP_SEO_MCP_DIR . 'includes/mcp/class-finding-formatter.php';
	require_once WP_SEO_MCP_DIR . 'includes/mcp/class-mcp-resources.php';
	require_once WP_SEO_MCP_DIR . 'includes/mcp/class-abilities-bridge.php';
	require_once WP_SEO_MCP_DIR . 'includes/mcp/class-jsonrpc-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/mcp/class-rest-controller.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-gsc-store.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-gsc-client.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-snapshot-store.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-safe-http-probe.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-regression-guard-service.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-content-decay-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-content-similarity-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-content-disposition-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-incident-triage-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-elementor-v2-service.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-gutenberg-service.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-classic-html-service.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-content-indexer.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-internal-link-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-preflight-analyzer.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/interface-seo-data-provider.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-dataforseo-provider.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-serper-provider.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-byok-provider-manager.php';
	require_once WP_SEO_MCP_DIR . 'includes/helpers/class-keyword-intelligence-scorer.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-keyword-intelligence-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-competitor-intelligence-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-optimization-bundle-compiler.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-entity-integrity-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-bulk-job-runner.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-report-generator.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-client-approval-portal.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-webhook-dispatcher.php';
	require_once WP_SEO_MCP_DIR . 'includes/integrations/class-woocommerce-revenue-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-server-auditor.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-cache-bridge.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-runtime-tweaks.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-lcp-media-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-builder-auditor.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-watchdog-correlator.php';
	require_once WP_SEO_MCP_DIR . 'includes/performance/class-cloudflare-byok-client.php';
	require_once WP_SEO_MCP_DIR . 'includes/mutations/class-media-mutation-handler.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-audit-posts.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-links.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-update-meta.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-media-alt.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-gsc.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-indexability.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-redirects.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-schema.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-taxonomies.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-elementor-audit.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-elementor-text.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-rendered-content.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-schema-graph.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-gsc-opportunities.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-cwv.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-seo-controls.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-gutenberg-blocks.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-classic-html.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-post-core-text.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-editable-surfaces.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-site-meta-text.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-keyword-research.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-competitor-intelligence.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-optimization-bundle.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-site-health.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-internal-links-manager.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-bulk-operations.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-reports.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-woocommerce-seo.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-woocommerce-manager.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-diagnose-page.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-performance-health.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-performance-manager.php';
	require_once WP_SEO_MCP_DIR . 'includes/tools/class-tool-assets-lcp.php';
}

/**
 * راه‌اندازی تنبل Runtime کامل MCP (فقط در درخواست‌های REST/Abilities/Admin).
 *
 * @return array<string, object>
 */
function boot_mcp_runtime( bool $force_fresh = false ): array {
	static $runtime = null;
	if ( null !== $runtime && ! $force_fresh ) {
		return $runtime;
	}

	load_mcp_dependencies();

	$settings         = get_settings();
	$auth             = new Security\Auth();
	$guard            = new Security\Guard( $auth );
	$adapter          = Adapters\Native_Adapter::detect_active_adapter();
	$redirect_adapter = Adapters\Null_Redirect_Adapter::detect_active_redirect_adapter();
	$logger           = new Security\Audit_Logger( $adapter, $auth, $redirect_adapter );
	$registry         = new MCP\Tool_Registry();
	$registry->set_profile( (string) ( $settings['tool_profile'] ?? 'full' ) );
	$registry->set_tool_filters(
		isset( $settings['allowed_tools'] ) && is_array( $settings['allowed_tools'] ) ? $settings['allowed_tools'] : [],
		isset( $settings['disabled_tools'] ) && is_array( $settings['disabled_tools'] ) ? $settings['disabled_tools'] : []
	);

	$indexer     = new Integrations\Content_Indexer( $guard, $adapter, $redirect_adapter );
	$gsc_store   = new Integrations\GSC_Store();
	$gsc_client  = new Integrations\GSC_Client();
	$link_engine = new Integrations\Internal_Link_Engine( $indexer );
	$job_runner  = new Integrations\Bulk_Job_Runner( $guard, $adapter, $logger, $auth, $redirect_adapter, $indexer, $link_engine );

	// ثبت ابزارهای پایه سئو.
	( new Tools\Tool_Audit_Posts( $guard, $adapter ) )->register( $registry );
	( new Tools\Tool_Internal_Links( $guard, $indexer ) )->register( $registry );
	( new Tools\Tool_Internal_Links_Manager( $guard, $link_engine, $logger, $indexer ) )->register( $registry );
	( new Tools\Tool_Bulk_Operations( $guard, $job_runner, $logger ) )->register( $registry );
	( new Tools\Tool_Update_Meta( $guard, $adapter, $logger ) )->register( $registry );
	( new Tools\Tool_Media_Alt( $guard, $logger ) )->register( $registry );

	// ثبت ابزارهای پیشرفته سئو نسخه 1.1.0 و 1.2.0.
	( new Tools\Tool_Indexability( $guard, $adapter, $indexer, $redirect_adapter, $gsc_client ) )->register( $registry );
	( new Tools\Tool_Redirects( $guard, $logger, $redirect_adapter, $adapter, $indexer, $gsc_store, $job_runner ) )->register( $registry );
	( new Tools\Tool_Schema( $guard, $adapter ) )->register( $registry );
	( new Tools\Tool_Taxonomies( $guard, $adapter ) )->register( $registry );
	( new Tools\Tool_Elementor_Audit( $guard ) )->register( $registry );
	( new Tools\Tool_Elementor_Text( $guard, $logger ) )->register( $registry );

	// ثبت ابزارهای نسخه 1.3.0+.
	( new Tools\Tool_Rendered_Content( $guard, $adapter ) )->register( $registry );
	( new Tools\Tool_Schema_Graph( $guard, $logger, $adapter ) )->register( $registry );
	( new Tools\Tool_CWV( $guard ) )->register( $registry );
	( new Tools\Tool_SEO_Controls( $guard, $logger ) )->register( $registry );
	( new Tools\Tool_Gutenberg_Blocks( $guard, $logger ) )->register( $registry );
	( new Tools\Tool_Classic_HTML( $guard, $logger ) )->register( $registry );
	( new Tools\Tool_Post_Core_Text( $guard, $logger ) )->register( $registry );
	( new Tools\Tool_Editable_Surfaces( $guard, $adapter ) )->register( $registry );
	( new Tools\Tool_Site_Meta_Text( $guard, $logger, $adapter ) )->register( $registry );
	( new Tools\Tool_Site_Health( $guard, $adapter, $logger, $redirect_adapter, $indexer, $gsc_store ) )->register( $registry );

	// ثبت ابزارهای Google Search Console در صورت پیکربندی (wp-config.php یا تنظیم رمزنگاری‌شده پیشخوان).
	$report_generator   = new Integrations\Report_Generator( $guard, $adapter, $logger, $redirect_adapter, $indexer, $link_engine, $gsc_store );
	$approval_portal    = new Integrations\Client_Approval_Portal( $logger );
	$webhook_dispatcher = new Integrations\Webhook_Dispatcher();
	$webhook_dispatcher->register_hooks();

	( new Tools\Tool_Reports( $guard, $report_generator, $approval_portal, $webhook_dispatcher ) )->register( $registry );
	if ( Tools\Tool_WooCommerce_SEO::is_woocommerce_active() ) {
		( new Tools\Tool_WooCommerce_SEO( $guard, $adapter, $gsc_store ) )->register( $registry );
		( new Tools\Tool_WooCommerce_Manager( $guard, $adapter, $logger, $redirect_adapter ) )->register( $registry );
	}
	( new Tools\Tool_Diagnose_Page( $adapter, $guard, $indexer, $gsc_store ) )->register( $registry );
	$preflight_v380 = new Integrations\Preflight_Analyzer( $adapter, $guard, $indexer, $gsc_store, $redirect_adapter );
	$rendered_v400  = new Tools\Tool_Rendered_Content( $guard, $adapter );
	$comp_engine    = new Integrations\Competitor_Intelligence_Engine( $guard, $adapter, $rendered_v400 );
	$kw_engine      = new Integrations\Keyword_Intelligence_Engine( $gsc_store, $indexer, $adapter, $preflight_v380, $comp_engine );
	$byok_manager   = new Integrations\BYOK_Provider_Manager();
	$byok_manager->register_provider( new Integrations\Serper_Provider() );
	$byok_manager->register_provider( new Integrations\DataForSEO_Provider() );
	$bundle_comp    = new Integrations\Optimization_Bundle_Compiler( $guard, $adapter, $logger, $preflight_v380, $approval_portal, $link_engine, $redirect_adapter );
	( new Tools\Tool_Keyword_Research( $guard, $kw_engine, $byok_manager ) )->register( $registry );
	( new Tools\Tool_Optimization_Bundle( $guard, $bundle_comp ) )->register( $registry );
	( new Tools\Tool_Competitor_Intelligence( $guard, $comp_engine ) )->register( $registry );
	( new Tools\Tool_Performance_Health( $guard, null, null, null, $logger, $gsc_store, $webhook_dispatcher ) )->register( $registry );
	( new Tools\Tool_Performance_Manager( $guard, $logger ) )->register( $registry );
	( new Tools\Tool_Assets_LCP( $guard ) )->register( $registry );

	if ( ! empty( $settings['enable_performance_module'] ) ) {
		Performance\Perf_Cache_Bridge::register_debounced_hooks();
	}

	if ( $gsc_client->is_configured() ) {
		( new Tools\Tool_GSC( $gsc_client, $guard, $gsc_store ) )->register( $registry );
		( new Tools\Tool_GSC_Opportunities( $gsc_client, $logger, $gsc_store, $guard, $adapter, $indexer ) )->register( $registry );
	}

	// هوک‌های سبک پل ناوگان آژانس / MainWP (فقط هنگام فعال بودن Runtime، بدون وابستگی اجباری).
	add_filter(
		'wp_seo_mcp_fleet_health_snapshot',
		static function ( array $snapshot, string $connector = '' ) use ( $report_generator ): array {
			if ( ! empty( $snapshot['site_id'] ) || ! empty( $snapshot['plugin_version'] ) ) {
				return $snapshot;
			}
			$days = isset( $snapshot['lookback_days'] ) ? max( 1, min( 180, (int) $snapshot['lookback_days'] ) ) : 28;
			$snap = $report_generator->build_health_snapshot( $days );
			if ( '' !== $connector ) {
				$snap['connector'] = sanitize_key( $connector );
			}
			return $snap;
		},
		10,
		2
	);

	add_filter(
		'wp_seo_mcp_fleet_pending_queue',
		static function ( array $queue_summary, int $limit = 50, string $connector = '' ) use ( $logger ): array {
			if ( ! empty( $queue_summary ) ) {
				return $queue_summary;
			}
			$safe_lim = max( 1, min( 100, $limit ) );
			$rows     = $logger->get_logs( $safe_lim, Security\Audit_Logger::STATUS_PENDING );
			$items    = [];
			$stale    = 0;
			foreach ( $rows as $row ) {
				$is_stale = $logger->is_log_stale( $row );
				if ( $is_stale ) {
					$stale++;
				}
				$items[] = [
					'log_id'     => (int) ( $row['id'] ?? 0 ),
					'post_id'    => (int) ( $row['post_id'] ?? 0 ),
					'tool_name'  => (string) ( $row['tool_name'] ?? '' ),
					'field_key'  => (string) ( $row['field_key'] ?? '' ),
					'risk_level' => (string) ( $row['risk_level'] ?? 'medium' ),
					'batch_id'   => (string) ( $row['batch_id'] ?? '' ),
					'is_stale'   => $is_stale,
					'created_at' => (string) ( $row['created_at'] ?? '' ),
				];
			}
			$out = [
				'pending_count' => count( $items ),
				'stale_count'   => $stale,
				'items'         => $items,
			];
			if ( '' !== $connector ) {
				$out['connector'] = sanitize_key( $connector );
			}
			return $out;
		},
		10,
		3
	);

	add_filter(
		'wp_seo_mcp_fleet_report_payload',
		static function ( array $report_payload, string $report_type = 'executive_health', int $days = 30, string $connector = '' ) use ( $report_generator ): array {
			if ( ! empty( $report_payload ) ) {
				return $report_payload;
			}
			$res = $report_generator->generate( $report_type, 'json', [ 'days' => max( 1, min( 180, $days ) ), 'limit' => 50 ] );
			if ( is_wp_error( $res ) || ! is_array( $res ) ) {
				return [];
			}
			if ( '' !== $connector ) {
				$res['connector'] = sanitize_key( $connector );
			}
			return $res;
		},
		10,
		4
	);

	/**
	 * هوک توسعه‌پذیری برای ثبت ابزارهای سفارشی اضافی.
	 */
	do_action( 'wp_seo_mcp_register_tools', $registry, $guard, $adapter, $logger );

	$abilities_bridge = new MCP\Abilities_Bridge( $registry );
	$resources        = new MCP\MCP_Resources( $guard, $adapter, $logger, $redirect_adapter, $report_generator, $byok_manager );
	$handler          = new MCP\JsonRpc_Handler( $registry, $auth, $resources );
	$controller       = new MCP\Rest_Controller( $auth, $handler );
	$oauth_server     = new Security\OAuth_Server();

	$runtime = [
		'auth'             => $auth,
		'oauth_server'     => $oauth_server,
		'guard'            => $guard,
		'adapter'          => $adapter,
		'redirect_adapter' => $redirect_adapter,
		'logger'           => $logger,
		'registry'         => $registry,
		'indexer'          => $indexer,
		'link_engine'      => $link_engine,
		'job_runner'       => $job_runner,
		'gsc_store'        => $gsc_store,
		'gsc_client'       => $gsc_client,
		'report_generator' => $report_generator,
		'approval_portal'  => $approval_portal,
		'webhooks'         => $webhook_dispatcher,
		'abilities_bridge' => $abilities_bridge,
		'resources'        => $resources,
		'handler'          => $handler,
		'controller'       => $controller,
	];

	return $runtime;
}

/**
 * ثبت سبک هوک‌های Discovery استاندارد OAuth 2.1 (/.well-known/oauth-*).
 * کلاس سنگین OAuth_Server (~68KB) تنها زمانی بارگذاری می‌شود که درخواست واقعاً به مسیر /.well-known/oauth-* برسد.
 */
function register_lazy_oauth_well_known_hooks(): void {
	add_action(
		'init',
		static function (): void {
			if ( function_exists( 'add_rewrite_rule' ) ) {
				add_rewrite_rule(
					'^\.well-known/oauth-protected-resource/wp-json/seo-mcp/v1/mcp/?$',
					'index.php?wp_seo_mcp_well_known=oauth-protected-resource',
					'top'
				);
				add_rewrite_rule(
					'^\.well-known/oauth-authorization-server/wp-json/seo-mcp/v1/oauth/?$',
					'index.php?wp_seo_mcp_well_known=oauth-authorization-server',
					'top'
				);
				add_rewrite_rule(
					'^\.well-known/oauth-protected-resource/?$',
					'index.php?wp_seo_mcp_well_known=oauth-protected-resource',
					'top'
				);
				add_rewrite_rule(
					'^\.well-known/oauth-authorization-server/?$',
					'index.php?wp_seo_mcp_well_known=oauth-authorization-server',
					'top'
				);
			}
		}
	);

	add_filter(
		'query_vars',
		static function ( array $vars ): array {
			$vars[] = 'wp_seo_mcp_well_known';
			return $vars;
		}
	);

	add_action(
		'parse_request',
		static function ( $wp ): void {
			$is_well_known = is_object( $wp ) && ! empty( $wp->query_vars['wp_seo_mcp_well_known'] );
			if ( ! $is_well_known && ! empty( $_SERVER['REQUEST_URI'] ) ) {
				$path = (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
				$path = rtrim( '/' . ltrim( $path, '/' ), '/' );
				$is_well_known = in_array(
					$path,
					[
						'/.well-known/oauth-protected-resource/wp-json/seo-mcp/v1/mcp',
						'/.well-known/oauth-protected-resource',
						'/.well-known/oauth-authorization-server/wp-json/seo-mcp/v1/oauth',
						'/.well-known/oauth-authorization-server',
					],
					true
				);
			}

			if ( ! $is_well_known ) {
				return;
			}

			require_once WP_SEO_MCP_DIR . 'includes/security/class-auth.php';
			require_once WP_SEO_MCP_DIR . 'includes/security/class-oauth-server.php';
			( new Security\OAuth_Server() )->maybe_serve_well_known( $wp );
		},
		1
	);
}

/**
 * راه‌اندازی سبک افزونه روی plugins_loaded با اولویت 20 برای به حداقل رساندن سربار فرانت‌اند.
 */
function bootstrap(): void {
	if ( ! is_php_version_supported() ) {
		add_action( 'admin_notices', __NAMESPACE__ . '\\render_php_version_notice' );
		return;
	}

	if ( is_plugin_network_activated() ) {
		add_action( 'network_admin_notices', __NAMESPACE__ . '\\render_multisite_policy_notice' );
		add_action( 'admin_notices', __NAMESPACE__ . '\\render_multisite_policy_notice' );
		return;
	}

	maybe_upgrade_db();

	$adapter = Adapters\Native_Adapter::detect_active_adapter();
	if ( $adapter instanceof Adapters\Native_Adapter ) {
		$adapter->register_frontend_hooks();
	}

	( new Integrations\Schema_Runtime( $adapter->get_provider_name() ) )->register();
	( new Integrations\Llms_Runtime( $adapter ) )->register();
	( new Integrations\AI_Crawler_Governance() )->register();
	( new Integrations\AI_Bot_Telemetry() )->register();
	( new Integrations\Zero_Result_Search_Telemetry() )->register();
	( new Integrations\IndexNow_Client( $adapter ) )->register();

	$boot_settings = get_settings();
	if ( ! empty( $boot_settings['enable_performance_module'] ) ) {
		require_once WP_SEO_MCP_DIR . 'includes/performance/class-perf-runtime-tweaks.php';
		( new Performance\Perf_Runtime_Tweaks() )->register();
	}

	// هوک‌های تنبل ایندکس محتوا: فقط هنگام ذخیره یا حذف واقعی پست بارگذاری می‌شوند.
	$lazy_indexer = static function () use ( $adapter ): Integrations\Content_Indexer {
		static $indexer = null;
		if ( null === $indexer ) {
			require_once WP_SEO_MCP_DIR . 'includes/helpers/class-elementor-dom-helper.php';
			require_once WP_SEO_MCP_DIR . 'includes/integrations/class-elementor-v2-service.php';
			require_once WP_SEO_MCP_DIR . 'includes/adapters/interface-redirect-adapter.php';
			require_once WP_SEO_MCP_DIR . 'includes/security/class-auth.php';
			require_once WP_SEO_MCP_DIR . 'includes/security/class-guard.php';
			require_once WP_SEO_MCP_DIR . 'includes/integrations/class-content-indexer.php';
			$guard   = new Security\Guard( new Security\Auth() );
			$indexer = new Integrations\Content_Indexer( $guard, $adapter );
		}
		return $indexer;
	};

	add_action(
		'save_post',
		static function ( int $post_id, $post = null ) use ( $lazy_indexer ): void {
			$lazy_indexer()->on_save_post( $post_id, $post );
		},
		20,
		2
	);
	add_action(
		'trashed_post',
		static function ( int $post_id ) use ( $lazy_indexer ): void {
			$lazy_indexer()->on_delete_post( $post_id );
		},
		20,
		1
	);
	add_action(
		'deleted_post',
		static function ( int $post_id ) use ( $lazy_indexer ): void {
			$lazy_indexer()->on_delete_post( $post_id );
		},
		20,
		1
	);

	// ثبت تنبل مسیرهای Discovery استاندارد OAuth 2.1 (/.well-known/oauth-*) بدون بارگذاری OAuth_Server در فرانت‌اند عادی.
	register_lazy_oauth_well_known_hooks();

	// پردازشگر تنبل صف ناهمگام وب‌هوک‌ها (WP-Cron و Cron خارجی).
	add_action(
		'wp_seo_mcp_process_webhook_outbox',
		static function (): void {
			require_once WP_SEO_MCP_DIR . 'includes/security/class-secret-vault.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-policy-engine.php';
	require_once WP_SEO_MCP_DIR . 'includes/security/class-license-manager.php';
			require_once WP_SEO_MCP_DIR . 'includes/integrations/class-webhook-dispatcher.php';
			( new Integrations\Webhook_Dispatcher() )->process_outbox( 10, 6.0 );
		}
	);

	// ثبت تنبل مسیرهای REST API فقط هنگام مقداردهی REST.
	add_action(
		'rest_api_init',
		static function (): void {
			$runtime = boot_mcp_runtime();
			$runtime['controller']->register_routes();
			$runtime['oauth_server']->register_routes();
			$runtime['approval_portal']->register_routes();
		}
	);

	// ثبت تنبل دسته‌بندی و Abilities فقط هنگام مقداردهی WP Abilities API.
	add_action(
		'wp_abilities_api_categories_init',
		static function (): void {
			if ( ! function_exists( 'wp_register_ability_category' ) ) {
				return;
			}
			require_once WP_SEO_MCP_DIR . 'includes/mcp/class-abilities-bridge.php';
			MCP\Abilities_Bridge::register_category_definition();
		}
	);
	add_action(
		'wp_abilities_api_init',
		static function (): void {
			if ( ! function_exists( 'wp_register_ability' ) ) {
				return;
			}
			$runtime = boot_mcp_runtime();
			$runtime['abilities_bridge']->register_abilities();
		}
	);

	// ثبت کرون روزانه هرس خودکار داده‌های قدیمی و پایش دوگانه (فقط هنگام اجرا یا ادمین، صفر سربار فرانت‌اند).
	add_action( WP_SEO_MCP_RETENTION_CRON_HOOK, __NAMESPACE__ . '\\run_daily_retention' );
	add_action( WP_SEO_MCP_WATCHDOG_CRON_HOOK, __NAMESPACE__ . '\\run_scheduled_dual_watchdog' );

	if ( is_admin() ) {
		schedule_retention_cron();
		require_once WP_SEO_MCP_DIR . 'admin/class-settings-page.php';
		( new Admin\Settings_Page( null, null, null, static fn(): array => boot_mcp_runtime() ) )->register();
	}
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap', 20 );
