<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Admin;

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Integrations\AI_Crawler_Governance;
use WP_SEO_MCP\Integrations\BYOK_Provider_Manager;
use WP_SEO_MCP\Integrations\Competitor_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\DataForSEO_Provider;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Integrations\Serper_Provider;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Security\OAuth_Server;
use function WP_SEO_MCP\get_settings;
use const WP_SEO_MCP_OPTION_KEY;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings_Page {

	private const PAGE_SLUG = 'wp-seo-mcp';

	private ?Audit_Logger $logger;
	private ?SEO_Adapter_Interface $adapter;
	private ?Report_Generator $report_generator;
	private ?Tool_Registry $registry = null;
	private ?Keyword_Intelligence_Engine $kw_engine = null;
	private ?BYOK_Provider_Manager $byok_manager = null;

	/**
	 * کلوژر بارگذاری تنبل Runtime تا در سایر صفحات پیشخوان و admin-ajax سربار صفر باشد.
	 *
	 * @var callable|null
	 */
	private $runtime_loader;

	public function __construct(
		?Audit_Logger $logger = null,
		?SEO_Adapter_Interface $adapter = null,
		?Report_Generator $report_generator = null,
		?callable $runtime_loader = null
	) {
		$this->logger           = $logger;
		$this->adapter          = $adapter;
		$this->report_generator = $report_generator;
		$this->runtime_loader   = $runtime_loader;
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu_page' ] );
		add_action( 'admin_post_wp_seo_mcp_save_settings', [ $this, 'handle_save_settings' ] );
		add_action( 'admin_post_wp_seo_mcp_generate_token', [ $this, 'handle_generate_token' ] );
		add_action( 'admin_post_wp_seo_mcp_create_token', [ $this, 'handle_create_token' ] );
		add_action( 'admin_post_wp_seo_mcp_revoke_token', [ $this, 'handle_revoke_token' ] );
		add_action( 'admin_post_wp_seo_mcp_log_action', [ $this, 'handle_log_action' ] );
		add_action( 'admin_post_wp_seo_mcp_bulk_log_action', [ $this, 'handle_bulk_log_action' ] );
		add_action( 'admin_post_wp_seo_mcp_batch_action', [ $this, 'handle_batch_action' ] );
		add_action( 'admin_post_wp_seo_mcp_prune_logs', [ $this, 'handle_prune_logs' ] );
		add_action( 'admin_post_wp_seo_mcp_reject_stale', [ $this, 'handle_reject_stale' ] );
		add_action( 'admin_post_wp_seo_mcp_revoke_oauth_client', [ $this, 'handle_revoke_oauth_client' ] );
		add_action( 'admin_post_wp_seo_mcp_prune_oauth', [ $this, 'handle_prune_oauth' ] );
		add_action( 'admin_post_wp_seo_mcp_save_gsc', [ $this, 'handle_save_gsc' ] );
		add_action( 'admin_post_wp_seo_mcp_delete_gsc', [ $this, 'handle_delete_gsc' ] );
		add_action( 'admin_post_wp_seo_mcp_prune_gsc', [ $this, 'handle_prune_gsc' ] );
		add_action( 'admin_post_wp_seo_mcp_save_branding', [ $this, 'handle_save_branding' ] );
		add_action( 'admin_post_wp_seo_mcp_export_report', [ $this, 'handle_export_report' ] );
		add_action( 'admin_post_wp_seo_mcp_toggle_ui_mode', [ $this, 'handle_toggle_ui_mode' ] );
		add_action( 'admin_post_wp_seo_mcp_complete_wizard', [ $this, 'handle_complete_wizard' ] );
		add_action( 'admin_post_wp_seo_mcp_skip_wizard', [ $this, 'handle_skip_wizard' ] );
		add_action( 'admin_post_wp_seo_mcp_save_crawler_policy', [ $this, 'handle_save_crawler_policy' ] );
		add_action( 'admin_post_wp_seo_mcp_activate_license', [ $this, 'handle_activate_license' ] );
		add_action( 'admin_post_wp_seo_mcp_recheck_license', [ $this, 'handle_recheck_license' ] );
		add_action( 'admin_post_wp_seo_mcp_deactivate_license', [ $this, 'handle_deactivate_license' ] );
		add_action( 'admin_post_wp_seo_mcp_register_webhook', [ $this, 'handle_register_webhook' ] );
		add_action( 'admin_post_wp_seo_mcp_delete_webhook', [ $this, 'handle_delete_webhook' ] );
		add_action( 'admin_post_wp_seo_mcp_ping_webhook', [ $this, 'handle_ping_webhook' ] );
		add_action( 'admin_post_wp_seo_mcp_save_serper', [ $this, 'handle_save_serper' ] );
		add_action( 'admin_post_wp_seo_mcp_delete_serper', [ $this, 'handle_delete_serper' ] );
		add_action( 'admin_post_wp_seo_mcp_save_dataforseo', [ $this, 'handle_save_dataforseo' ] );
		add_action( 'admin_post_wp_seo_mcp_delete_dataforseo', [ $this, 'handle_delete_dataforseo' ] );
		add_action( 'admin_post_wp_seo_mcp_export_keywords', [ $this, 'handle_export_keywords' ] );
		add_action( 'admin_post_wp_seo_mcp_toggle_perf_kill_switch', [ $this, 'handle_toggle_perf_kill_switch' ] );
		add_action( 'admin_post_wp_seo_mcp_save_psi_key', [ $this, 'handle_save_psi_key' ] );
		add_action( 'admin_post_wp_seo_mcp_delete_psi_key', [ $this, 'handle_delete_psi_key' ] );
		add_action( 'admin_post_wp_seo_mcp_save_cloudflare', [ $this, 'handle_save_cloudflare' ] );
		add_action( 'admin_post_wp_seo_mcp_delete_cloudflare', [ $this, 'handle_delete_cloudflare' ] );
	}

	public function add_menu_page(): void {
		add_options_page(
			'تنظیمات WP SEO MCP',
			'SEO MCP',
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'شما مجوز دسترسی به این صفحه را ندارید.' );
		}

		$this->ensure_runtime();
		require_once WP_SEO_MCP_DIR . 'includes/admin/class-admin-preview-renderer.php';

		$settings = get_settings();
		$raw_tab  = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'overview';

		// Backwards-compatible aliases: ?tab=queue and ?tab=logs map cleanly into unified Activity Center.
		$activity_view = isset( $_GET['view'] ) ? sanitize_key( (string) wp_unslash( $_GET['view'] ) ) : '';
		if ( 'queue' === $raw_tab ) {
			$active_tab    = 'activity';
			$activity_view = 'pending';
		} elseif ( 'logs' === $raw_tab ) {
			$active_tab    = 'activity';
			$activity_view = 'history';
		} elseif ( in_array( $raw_tab, [ 'overview', 'keywords', 'connect', 'activity', 'reports', 'settings' ], true ) ) {
			$active_tab = $raw_tab;
		} else {
			$active_tab = 'overview';
		}

		if ( ! in_array( $activity_view, [ 'pending', 'history' ], true ) ) {
			$activity_view = 'pending';
		}

		$ui_mode = isset( $settings['ui_mode'] ) && 'developer' === $settings['ui_mode'] ? 'developer' : 'simple';
		if ( isset( $_GET['ui_mode'] ) ) {
			$req_ui_mode = sanitize_key( (string) wp_unslash( $_GET['ui_mode'] ) );
			if ( in_array( $req_ui_mode, [ 'simple', 'developer' ], true ) ) {
				$ui_mode = $req_ui_mode;
			}
		}
		$is_dev = ( 'developer' === $ui_mode );

		$log_status = isset( $_GET['log_status'] ) ? sanitize_key( (string) wp_unslash( $_GET['log_status'] ) ) : '';
		if ( ! in_array( $log_status, [ '', Audit_Logger::STATUS_APPLIED, Audit_Logger::STATUS_APPLY_MISMATCH, Audit_Logger::STATUS_REVERTED, Audit_Logger::STATUS_REJECTED ], true ) ) {
			$log_status = '';
		}

		$endpoint_url  = rest_url( 'seo-mcp/v1/mcp' );
		$provider_name = $this->adapter->get_provider_name();
		$pending_logs  = $this->logger->get_logs( 100, Audit_Logger::STATUS_PENDING );
		$pending_count = count( $pending_logs );
		$stale_count   = 0;
		if ( 'activity' === $active_tab && 'pending' === $activity_view && ! empty( $pending_logs ) ) {
			foreach ( $pending_logs as &$p_row ) {
				$is_stale           = $this->logger->is_log_stale( $p_row );
				$p_row['_is_stale'] = $is_stale;
				if ( $is_stale ) {
					$stale_count++;
				}
			}
			unset( $p_row );
		}
		$recent_logs = ( 'activity' === $active_tab && 'history' === $activity_view )
			? $this->logger->get_logs( 50, $log_status )
			: [];

		$users                 = [];
		$public_types          = [];
		$structural_types      = [];
		$oauth_clients         = [];
		$oauth_stats           = [];
		$health_checks         = [];
		$client_configs        = [];
		$health_snapshot       = [];
		$recent_activity       = [];
		$site_id               = '';
		$crawler_policy        = [];
		$webhooks_list         = [];
		$registered_tool_names = [];

		$force_wizard = isset( $_GET['wizard'] ) && '1' === (string) wp_unslash( $_GET['wizard'] );
		$show_wizard  = $force_wizard || ( 'overview' === $active_tab && empty( $settings['enabled'] ) && empty( $settings['wizard_completed'] ) );

		if ( $show_wizard ) {
			$users          = get_users(
				[
					'capability__in' => [ 'edit_others_posts' ],
					'fields'         => [ 'ID', 'user_login', 'display_name' ],
				]
			);
			$public_types   = get_post_types( [ 'public' => true ], 'objects' );
			unset( $public_types['attachment'] );
			$health_checks  = $this->build_endpoint_health_checks( $settings, $endpoint_url, $provider_name );
			$client_configs = $this->build_client_config_snippets( $endpoint_url );
		} elseif ( 'overview' === $active_tab ) {
			$health_snapshot = $this->get_report_generator()->build_health_snapshot( 28 );
			$recent_activity = $this->logger->get_logs( 5 );
			$site_id         = (string) ( $health_snapshot['site_id'] ?? '' );
			if ( $is_dev ) {
				$health_checks = $this->build_endpoint_health_checks( $settings, $endpoint_url, $provider_name );
			}
		} elseif ( 'connect' === $active_tab ) {
			$client_configs = $this->build_client_config_snippets( $endpoint_url );
			if ( $is_dev ) {
				$this->ensure_oauth_loaded();
				$oauth_clients = OAuth_Server::list_clients();
				$oauth_stats   = OAuth_Server::get_token_stats();
			}
		} elseif ( 'settings' === $active_tab ) {
			$users        = get_users(
				[
					'capability__in' => [ 'edit_others_posts' ],
					'fields'         => [ 'ID', 'user_login', 'display_name' ],
				]
			);
			$public_types     = get_post_types( [ 'public' => true ], 'objects' );
			unset( $public_types['attachment'] );
			$structural_types = self::get_structural_opt_in_post_types( $public_types );

			$this->ensure_crawler_loaded();
			$crawler_policy = AI_Crawler_Governance::get_policy();

			if ( $is_dev ) {
				$this->ensure_webhooks_loaded();
				$webhooks_list = ( new Webhook_Dispatcher() )->list_webhooks();
				if ( $this->registry ) {
					foreach ( $this->registry->get_definitions() as $t_def ) {
						if ( ! empty( $t_def['name'] ) ) {
							$registered_tool_names[] = (string) $t_def['name'];
						}
					}
				}
			}
		}

		$uid                      = get_current_user_id();
		$flash_key                = 'wp_seo_mcp_new_token_' . $uid;
		$generated_token          = (string) get_transient( $flash_key );
		if ( '' !== $generated_token ) {
			delete_transient( $flash_key );
		}

		$wh_flash_key             = 'wp_seo_mcp_new_webhook_secret_' . $uid;
		$generated_webhook_secret = (string) get_transient( $wh_flash_key );
		if ( '' !== $generated_webhook_secret ) {
			delete_transient( $wh_flash_key );
		}

		$bulk_key     = 'wp_seo_mcp_bulk_summary_' . $uid;
		$bulk_summary = get_transient( $bulk_key );
		if ( is_array( $bulk_summary ) ) {
			delete_transient( $bulk_key );
		} else {
			$bulk_summary = null;
		}

		$notice_code       = isset( $_GET['mcp_notice'] ) ? sanitize_key( (string) wp_unslash( $_GET['mcp_notice'] ) ) : '';
		$notice_err        = isset( $_GET['mcp_error'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['mcp_error'] ) ) : '';
		$conflict_log_id   = isset( $_GET['mcp_conflict_log_id'] ) ? absint( $_GET['mcp_conflict_log_id'] ) : 0;
		$conflict_batch_id = isset( $_GET['mcp_conflict_batch_id'] ) ? sanitize_key( (string) wp_unslash( $_GET['mcp_conflict_batch_id'] ) ) : '';
		$gsc_sync_status   = 'connect' === $active_tab ? ( new GSC_Store() )->get_sync_status() : [];
		$report_branding   = 'reports' === $active_tab ? Report_Generator::get_branding() : [];
		$kw_workspace      = 'keywords' === $active_tab ? $this->build_keywords_workspace_data() : [];

		require WP_SEO_MCP_DIR . 'admin/views/settings-view.php';
	}

	public function handle_toggle_ui_mode(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_toggle_ui_mode' );

		$target_mode = isset( $_POST['ui_mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['ui_mode'] ) ) : 'simple';
		if ( ! in_array( $target_mode, [ 'simple', 'developer' ], true ) ) {
			$target_mode = 'simple';
		}

		$return_tab  = isset( $_POST['return_tab'] ) ? sanitize_key( (string) wp_unslash( $_POST['return_tab'] ) ) : 'overview';
		$return_view = isset( $_POST['return_view'] ) ? sanitize_key( (string) wp_unslash( $_POST['return_view'] ) ) : '';

		$settings            = get_settings();
		$settings['ui_mode'] = $target_mode;
		update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

		$extra = [];
		if ( 'activity' === $return_tab && in_array( $return_view, [ 'pending', 'history' ], true ) ) {
			$extra['view'] = $return_view;
		}
		$this->redirect_back( $return_tab, 'ui_mode_updated', '', $extra );
	}

	public function handle_complete_wizard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_complete_wizard' );
		$this->ensure_runtime();

		$current       = get_settings();
		$allowed_modes = [ Guard::MODE_READ_ONLY, Guard::MODE_STAGING, Guard::MODE_LIVE_SAFE ];
		$mode          = isset( $_POST['execution_mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['execution_mode'] ) ) : Guard::MODE_STAGING;
		if ( ! in_array( $mode, $allowed_modes, true ) ) {
			$mode = Guard::MODE_STAGING;
		}

		$raw_types     = isset( $_POST['allowed_post_types'] ) && is_array( $_POST['allowed_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['allowed_post_types'] ) )
			: [ 'post', 'page' ];
		$allowed_types = self::filter_valid_post_types( $raw_types, [ 'post', 'page' ] );

		$tool_profile = isset( $current['tool_profile'] ) && is_string( $current['tool_profile'] ) ? sanitize_key( $current['tool_profile'] ) : 'full';
		if ( isset( $_POST['tool_profile'] ) ) {
			$candidate_profile = sanitize_key( (string) wp_unslash( $_POST['tool_profile'] ) );
			if ( in_array( $candidate_profile, Tool_Registry::ALLOWED_PROFILES, true ) ) {
				$tool_profile = $candidate_profile;
			}
		}

		$bound_user_id = isset( $_POST['bound_user_id'] ) ? absint( $_POST['bound_user_id'] ) : (int) ( $current['bound_user_id'] ?? 0 );
		if ( $bound_user_id <= 0 || ! get_userdata( $bound_user_id ) ) {
			$bound_user_id = get_current_user_id();
		}

		$current['enabled']            = ! empty( $_POST['enable_server'] );
		$current['execution_mode']     = $mode;
		$current['allowed_post_types'] = $allowed_types;
		$current['tool_profile']       = $tool_profile;
		$current['bound_user_id']      = $bound_user_id;
		$current['wizard_completed']   = true;

		update_option( WP_SEO_MCP_OPTION_KEY, $current, false );
		$this->redirect_back( 'overview', 'wizard_completed' );
	}

	/**
	 * شناسایی پست‌تایپ‌های ساختاری شناخته‌شده قالب‌ها/گوتنبرگ (مانند cms_block وودمارت و wp_block)
	 * که به‌طور پیش‌فرض عمومی نیستند، برای نمایش به‌صورت گزینه اختیاری (Opt-in) با هشدار در تنظیمات.
	 *
	 * @param array<string, object> $public_types
	 * @return array<string, object>
	 */
	public static function get_structural_opt_in_post_types( array $public_types = [] ): array {
		$known = [ 'cms_block', 'wp_block', 'woodmart_layout' ];
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wp_seo_mcp_structural_post_types', $known );
			if ( is_array( $filtered ) ) {
				$known = array_values( array_unique( array_filter( array_map( 'sanitize_key', $filtered ) ) ) );
			}
		}

		$found = [];
		foreach ( $known as $slug ) {
			if ( isset( $public_types[ $slug ] ) ) {
				continue;
			}
			if ( function_exists( 'get_post_type_object' ) ) {
				$obj = get_post_type_object( $slug );
				if ( is_object( $obj ) && ! empty( $obj->name ) ) {
					$found[ $slug ] = $obj;
				}
			}
		}

		return $found;
	}

	/**
	 * فیلتر کردن لیست پست‌تایپ‌های انتخاب‌شده فقط به پست‌تایپ‌های عمومی ثبت‌شده + پست‌تایپ‌های ساختاری Opt-in.
	 *
	 * @param string[] $raw_types
	 * @param string[] $fallback
	 * @return string[]
	 */
	public static function filter_valid_post_types( array $raw_types, array $fallback = [ 'post' ] ): array {
		$clean = array_values( array_unique( array_filter( array_map( 'sanitize_key', $raw_types ) ) ) );
		if ( function_exists( 'get_post_types' ) ) {
			$public_types = get_post_types( [ 'public' => true ], 'objects' );
			if ( is_array( $public_types ) && ! empty( $public_types ) ) {
				unset( $public_types['attachment'] );
				$structural_types = self::get_structural_opt_in_post_types( $public_types );
				$valid_slugs      = array_merge( array_keys( $public_types ), array_keys( $structural_types ) );
				$clean            = array_values( array_intersect( $clean, $valid_slugs ) );
			}
		}

		return ! empty( $clean ) ? $clean : $fallback;
	}

	public function handle_skip_wizard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_skip_wizard' );

		$current                     = get_settings();
		$current['wizard_completed'] = true;
		update_option( WP_SEO_MCP_OPTION_KEY, $current, false );

		$this->redirect_back( 'overview', 'wizard_skipped' );
	}

	public function handle_save_crawler_policy(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_crawler_policy' );
		$this->ensure_crawler_loaded();

		$profile = isset( $_POST['crawler_policy_profile'] ) ? sanitize_key( (string) wp_unslash( $_POST['crawler_policy_profile'] ) ) : 'none';
		if ( 'none' === $profile || '' === $profile ) {
			AI_Crawler_Governance::save_policy( [ 'enabled' => false ] );
			$this->redirect_back( 'settings', 'crawler_policy_saved' );
			return;
		}

		$raw_paths = isset( $_POST['crawler_disallow_paths'] ) ? (string) wp_unslash( $_POST['crawler_disallow_paths'] ) : '';
		$paths     = array_values(
			array_filter(
				array_map( 'trim', preg_split( '/[\r\n,]+/', $raw_paths ) ?: [] ),
				static fn( string $p ): bool => '' !== $p
			)
		);

		$sanitized = AI_Crawler_Governance::sanitize_policy(
			[
				'enabled'        => true,
				'profile'        => $profile,
				'disallow_paths' => $paths,
			]
		);
		if ( is_wp_error( $sanitized ) ) {
			$this->redirect_back( 'settings', '', $sanitized->get_error_message() );
			return;
		}

		AI_Crawler_Governance::save_policy( $sanitized );
		$this->redirect_back( 'settings', 'crawler_policy_saved' );
	}

	public function handle_register_webhook(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_register_webhook' );
		$this->ensure_webhooks_loaded();

		$url       = isset( $_POST['webhook_url'] ) ? (string) wp_unslash( $_POST['webhook_url'] ) : '';
		$label     = isset( $_POST['webhook_label'] ) ? (string) wp_unslash( $_POST['webhook_label'] ) : '';
		$agency_id = isset( $_POST['webhook_agency_id'] ) ? (string) wp_unslash( $_POST['webhook_agency_id'] ) : '';
		$events    = isset( $_POST['webhook_events'] ) && is_array( $_POST['webhook_events'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['webhook_events'] ) )
			: [];

		$res = ( new Webhook_Dispatcher() )->register_webhook( $url, $events, $label, $agency_id );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'settings', '', $res->get_error_message() );
			return;
		}

		if ( ! empty( $res['signing_secret'] ) ) {
			set_transient( 'wp_seo_mcp_new_webhook_secret_' . get_current_user_id(), (string) $res['signing_secret'], 60 );
		}
		$this->redirect_back( 'settings', 'webhook_registered' );
	}

	public function handle_delete_webhook(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		$webhook_id = isset( $_POST['webhook_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['webhook_id'] ) ) : '';
		check_admin_referer( 'wp_seo_mcp_delete_webhook_' . $webhook_id );
		$this->ensure_webhooks_loaded();

		if ( '' === $webhook_id || ! ( new Webhook_Dispatcher() )->delete_webhook( $webhook_id ) ) {
			$this->redirect_back( 'settings', '', 'وب‌هوک مورد نظر یافت نشد.' );
			return;
		}
		$this->redirect_back( 'settings', 'webhook_deleted' );
	}

	public function handle_ping_webhook(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		$webhook_id = isset( $_POST['webhook_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['webhook_id'] ) ) : '';
		check_admin_referer( 'wp_seo_mcp_ping_webhook_' . $webhook_id );
		$this->ensure_webhooks_loaded();

		$res = ( new Webhook_Dispatcher() )->send_test_ping( $webhook_id );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'settings', '', $res->get_error_message() );
			return;
		}
		$this->redirect_back( 'settings', 'webhook_pinged' );
	}

	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_settings' );
		$this->ensure_runtime();

		$current = get_settings();

		$allowed_modes = [ Guard::MODE_READ_ONLY, Guard::MODE_STAGING, Guard::MODE_LIVE_SAFE ];
		$mode          = isset( $_POST['execution_mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['execution_mode'] ) ) : Guard::MODE_READ_ONLY;
		if ( ! in_array( $mode, $allowed_modes, true ) ) {
			$mode = Guard::MODE_READ_ONLY;
		}

		$bound_user_id = isset( $_POST['bound_user_id'] ) ? absint( $_POST['bound_user_id'] ) : 0;
		if ( $bound_user_id > 0 && ! get_userdata( $bound_user_id ) ) {
			$bound_user_id = 0;
		}

		$raw_types     = isset( $_POST['allowed_post_types'] ) && is_array( $_POST['allowed_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['allowed_post_types'] ) )
			: [ 'post', 'page' ];
		$allowed_types = self::filter_valid_post_types( $raw_types, [ 'post' ] );

		$form_scope = isset( $_POST['form_scope'] ) ? sanitize_key( (string) wp_unslash( $_POST['form_scope'] ) ) : 'developer';
		$is_simple_submit = ( 'simple' === $form_scope );

		$rate_limit = $is_simple_submit
			? max( 5, min( 300, (int) ( $current['rate_limit_per_min'] ?? 60 ) ) )
			: max( 5, min( 300, isset( $_POST['rate_limit_per_min'] ) ? absint( $_POST['rate_limit_per_min'] ) : 60 ) );

		$retention_days = $is_simple_submit
			? max( 1, min( 365, (int) ( $current['log_retention_days'] ?? 90 ) ) )
			: max( 1, min( 365, isset( $_POST['log_retention_days'] ) ? absint( $_POST['log_retention_days'] ) : 90 ) );

		$allowed_cors = isset( $current['allowed_cors_origins'] ) && is_array( $current['allowed_cors_origins'] )
			? $current['allowed_cors_origins']
			: [];
		if ( ! $is_simple_submit && array_key_exists( 'allowed_cors_origins', $_POST ) ) {
			$allowed_cors = Auth::parse_allowed_cors_origins( wp_unslash( $_POST['allowed_cors_origins'] ) );
		}

		$tool_profile = isset( $current['tool_profile'] ) && is_string( $current['tool_profile'] )
			? sanitize_key( $current['tool_profile'] )
			: 'full';
		if ( array_key_exists( 'tool_profile', $_POST ) ) {
			$candidate_profile = sanitize_key( (string) wp_unslash( $_POST['tool_profile'] ) );
			if ( in_array( $candidate_profile, Tool_Registry::ALLOWED_PROFILES, true ) ) {
				$tool_profile = $candidate_profile;
			}
		}

		$allowed_tools  = isset( $current['allowed_tools'] ) && is_array( $current['allowed_tools'] ) ? $current['allowed_tools'] : [];
		$disabled_tools = isset( $current['disabled_tools'] ) && is_array( $current['disabled_tools'] ) ? $current['disabled_tools'] : [];
		if ( ! $is_simple_submit && array_key_exists( 'allowed_tools', $_POST ) ) {
			$raw_allow     = is_array( $_POST['allowed_tools'] ) ? wp_unslash( $_POST['allowed_tools'] ) : preg_split( '/[\s,]+/', (string) wp_unslash( $_POST['allowed_tools'] ), -1, PREG_SPLIT_NO_EMPTY );
			$allowed_tools = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $raw_allow ) ) ) );
		}
		if ( ! $is_simple_submit && array_key_exists( 'disabled_tools', $_POST ) ) {
			$raw_deny       = is_array( $_POST['disabled_tools'] ) ? wp_unslash( $_POST['disabled_tools'] ) : preg_split( '/[\s,]+/', (string) wp_unslash( $_POST['disabled_tools'] ), -1, PREG_SPLIT_NO_EMPTY );
			$disabled_tools = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $raw_deny ) ) ) );
		}

		if ( $is_simple_submit ) {
			$allow_private_posts                 = ! empty( $current['allow_private_posts'] );
			$protect_page_builders               = array_key_exists( 'protect_page_builders', $current ) ? ! empty( $current['protect_page_builders'] ) : true;
			$trust_proxy_headers                 = ! empty( $current['trust_proxy_headers'] );
			$enable_ai_markdown_delivery         = ! empty( $current['enable_ai_markdown_delivery'] );
			$enable_ai_bot_telemetry             = ! empty( $current['enable_ai_bot_telemetry'] );
			$enable_performance_module           = ! empty( $current['enable_performance_module'] );
			$enable_zero_result_search_telemetry = ! empty( $current['enable_zero_result_search_telemetry'] );
			$enable_scheduled_dual_watchdog      = ! empty( $current['enable_scheduled_dual_watchdog'] );
			$indexnow_enabled                    = ! empty( $current['enable_indexnow'] );
			$indexnow_key                        = (string) ( $current['indexnow_key'] ?? '' );
			$allowed_custom_meta_keys            = \WP_SEO_MCP\Tools\Tool_Site_Meta_Text::sanitize_meta_key_allowlist( $current['allowed_custom_meta_keys'] ?? [] );
		} else {
			$allow_private_posts                 = ! empty( $_POST['allow_private_posts'] );
			$protect_page_builders               = ! empty( $_POST['protect_page_builders'] );
			$trust_proxy_headers                 = ! empty( $_POST['trust_proxy_headers'] );
			$enable_ai_markdown_delivery         = ! empty( $_POST['enable_ai_markdown_delivery'] );
			$enable_ai_bot_telemetry             = ! empty( $_POST['enable_ai_bot_telemetry'] );
			$enable_performance_module           = ! empty( $_POST['enable_performance_module'] );
			$enable_zero_result_search_telemetry = ! empty( $_POST['enable_zero_result_search_telemetry'] );
			$enable_scheduled_dual_watchdog      = ! empty( $_POST['enable_scheduled_dual_watchdog'] );
			$indexnow_enabled                    = ! empty( $_POST['enable_indexnow'] );
			$indexnow_key                        = \WP_SEO_MCP\Integrations\IndexNow_Client::sanitize_key_value(
				isset( $_POST['indexnow_key'] ) ? (string) wp_unslash( $_POST['indexnow_key'] ) : (string) ( $current['indexnow_key'] ?? '' )
			);
			if ( $indexnow_enabled && '' === $indexnow_key ) {
				$indexnow_key = \WP_SEO_MCP\Integrations\IndexNow_Client::generate_key();
			}
			$allowed_custom_meta_keys = \WP_SEO_MCP\Tools\Tool_Site_Meta_Text::sanitize_meta_key_allowlist(
				isset( $_POST['allowed_custom_meta_keys'] ) ? (string) wp_unslash( $_POST['allowed_custom_meta_keys'] ) : []
			);
		}

		$updated = array_merge(
			$current,
			[
				'enabled'                             => ! empty( $_POST['enabled'] ),
				'token_hash'                          => (string) ( $current['token_hash'] ?? '' ),
				'api_tokens'                          => isset( $current['api_tokens'] ) && is_array( $current['api_tokens'] ) ? $current['api_tokens'] : [],
				'bound_user_id'                       => $bound_user_id,
				'execution_mode'                      => $mode,
				'allowed_post_types'                  => $allowed_types,
				'allow_private_posts'                 => $allow_private_posts,
				'protect_page_builders'               => $protect_page_builders,
				'trust_proxy_headers'                 => $trust_proxy_headers,
				'rate_limit_per_min'                  => $rate_limit,
				'log_retention_days'                  => $retention_days,
				'allowed_cors_origins'                => $allowed_cors,
				'tool_profile'                        => $tool_profile,
				'allowed_tools'                       => $allowed_tools,
				'disabled_tools'                      => $disabled_tools,
				'enable_ai_markdown_delivery'         => $enable_ai_markdown_delivery,
				'enable_ai_bot_telemetry'             => $enable_ai_bot_telemetry,
				'enable_performance_module'           => $enable_performance_module,
				'enable_zero_result_search_telemetry' => $enable_zero_result_search_telemetry,
				'enable_scheduled_dual_watchdog'      => $enable_scheduled_dual_watchdog,
				'enable_indexnow'                     => $indexnow_enabled,
				'indexnow_key'                        => $indexnow_key,
				'ui_mode'                             => isset( $current['ui_mode'] ) && 'developer' === $current['ui_mode'] ? 'developer' : 'simple',
				'wizard_completed'                    => ! empty( $current['wizard_completed'] ),
				'allowed_custom_meta_keys'            => $allowed_custom_meta_keys,
			]
		);

		update_option( WP_SEO_MCP_OPTION_KEY, $updated, false );

		$prev_watchdog = ! empty( $current['enable_scheduled_dual_watchdog'] );
		if ( $prev_watchdog !== $enable_scheduled_dual_watchdog && function_exists( 'WP_SEO_MCP\\schedule_watchdog_cron' ) ) {
			\WP_SEO_MCP\schedule_watchdog_cron( $enable_scheduled_dual_watchdog );
		}

		$this->redirect_back( 'settings', 'settings_saved' );
	}

	public function handle_create_token(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_create_token' );
		$this->ensure_runtime();

		$label    = isset( $_POST['token_label'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['token_label'] ) ) : 'MCP Client';
		$scopes   = isset( $_POST['token_scopes'] ) && is_array( $_POST['token_scopes'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['token_scopes'] ) )
			: [ 'read_only' ];
		$ttl_days = isset( $_POST['token_ttl_days'] ) ? absint( $_POST['token_ttl_days'] ) : 0;

		$created = Auth::create_scoped_token_record( $label, $scopes, $ttl_days );

		$settings               = get_settings();
		$tokens                 = isset( $settings['api_tokens'] ) && is_array( $settings['api_tokens'] ) ? $settings['api_tokens'] : [];
		$tokens[]               = $created['record'];
		$settings['api_tokens'] = array_values( $tokens );

		if ( empty( $settings['bound_user_id'] ) ) {
			$settings['bound_user_id'] = get_current_user_id();
		}

		update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

		$flash_key = 'wp_seo_mcp_new_token_' . get_current_user_id();
		set_transient( $flash_key, $created['raw'], 60 );

		$this->redirect_back( 'connect', 'token_generated' );
	}

	public function handle_revoke_token(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}

		$token_id = isset( $_POST['token_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['token_id'] ) ) : '';
		check_admin_referer( 'wp_seo_mcp_revoke_token_' . $token_id );
		$this->ensure_runtime();

		$settings = get_settings();

		if ( 'legacy_default' === $token_id ) {
			$settings['token_hash'] = '';
			update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );
			$this->redirect_back( 'connect', 'token_revoked' );
			return;
		}

		$tokens = isset( $settings['api_tokens'] ) && is_array( $settings['api_tokens'] ) ? $settings['api_tokens'] : [];
		$found  = false;
		foreach ( $tokens as &$tok ) {
			if ( is_array( $tok ) && ( $tok['id'] ?? '' ) === $token_id ) {
				$tok['revoked'] = true;
				$found          = true;
			}
		}
		unset( $tok );

		if ( ! $found ) {
			$this->redirect_back( 'connect', '', 'توکن مورد نظر یافت نشد.' );
			return;
		}

		$settings['api_tokens'] = $tokens;
		update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

		$this->redirect_back( 'connect', 'token_revoked' );
	}

	public function handle_generate_token(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_generate_token' );
		$this->ensure_runtime();

		$pair                   = Auth::generate_token_pair();
		$settings               = get_settings();
		$settings['token_hash'] = $pair['hash'];

		if ( empty( $settings['bound_user_id'] ) ) {
			$settings['bound_user_id'] = get_current_user_id();
		}

		update_option( WP_SEO_MCP_OPTION_KEY, $settings, false );

		$flash_key = 'wp_seo_mcp_new_token_' . get_current_user_id();
		set_transient( $flash_key, $pair['raw'], 60 );

		$this->redirect_back( 'connect', 'token_generated' );
	}

	public function handle_log_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}

		$log_id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
		$action = isset( $_POST['mcp_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['mcp_action'] ) ) : '';
		$tab    = isset( $_POST['return_tab'] ) ? sanitize_key( (string) wp_unslash( $_POST['return_tab'] ) ) : 'queue';

		check_admin_referer( 'wp_seo_mcp_log_action_' . $log_id );
		$this->ensure_runtime();

		if ( $log_id <= 0 ) {
			$this->redirect_back( $tab, '', 'شناسه لاگ نامعتبر است.' );
		}

		switch ( $action ) {
			case 'approve':
				$result = $this->logger->apply_staged( $log_id );
				$notice = 'change_approved';
				break;

			case 'reject':
				$result = $this->logger->reject_staged( $log_id );
				$notice = 'change_rejected';
				break;

			case 'rollback':
				$result = $this->logger->rollback( $log_id, false );
				$notice = 'change_reverted';
				break;

			case 'force_rollback':
				$result = $this->logger->rollback( $log_id, true );
				$notice = 'change_reverted';
				break;

			default:
				$this->redirect_back( $tab, '', 'عملیات درخواستی نامعتبر است.' );
				return;
		}

		if ( is_wp_error( $result ) ) {
			$extra = [];
			if ( 'mcp_rollback_conflict' === $result->get_error_code() ) {
				$extra['mcp_conflict_log_id'] = $log_id;
			}
			$this->redirect_back( $tab, '', $result->get_error_message(), $extra );
		}

		$this->redirect_back( $tab, $notice );
	}

	public function handle_bulk_log_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_bulk_log_action' );
		$this->ensure_runtime();

		$bulk_action = isset( $_POST['bulk_mcp_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['bulk_mcp_action'] ) ) : '';
		$raw_ids     = isset( $_POST['log_ids'] ) && is_array( $_POST['log_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['log_ids'] ) ) : [];

		if ( empty( $raw_ids ) ) {
			$this->redirect_back( 'queue', '', 'حداقل یک مورد را از صف انتخاب کنید.' );
			return;
		}

		if ( 'bulk_approve' === $bulk_action ) {
			$summary           = $this->logger->bulk_apply_staged( $raw_ids );
			$summary['action'] = 'approve';
		} elseif ( 'bulk_reject' === $bulk_action ) {
			$summary           = $this->logger->bulk_reject_staged( $raw_ids );
			$summary['action'] = 'reject';
		} else {
			$this->redirect_back( 'queue', '', 'عملیات گروهی نامعتبر است.' );
			return;
		}

		set_transient( 'wp_seo_mcp_bulk_summary_' . get_current_user_id(), $summary, 60 );

		$notice = 'bulk_approve' === $bulk_action ? 'bulk_approved' : 'bulk_rejected';
		$this->redirect_back( 'queue', $notice );
	}

	public function handle_batch_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}

		$batch_id     = isset( $_POST['batch_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['batch_id'] ) ) : '';
		$batch_action = isset( $_POST['batch_mcp_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['batch_mcp_action'] ) ) : '';
		$tab          = isset( $_POST['return_tab'] ) ? sanitize_key( (string) wp_unslash( $_POST['return_tab'] ) ) : 'queue';

		check_admin_referer( 'wp_seo_mcp_batch_action_' . $batch_id );
		$this->ensure_runtime();

		if ( '' === $batch_id ) {
			$this->redirect_back( $tab, '', 'شناسه دسته (batch_id) نامعتبر است.' );
			return;
		}

		$extra = [];
		if ( 'approve_batch' === $batch_action ) {
			$summary           = $this->logger->approve_batch( $batch_id );
			$summary['action'] = 'approve';
			$notice            = 'batch_approved';
		} elseif ( 'reject_batch' === $batch_action ) {
			$summary           = $this->logger->reject_batch( $batch_id );
			$summary['action'] = 'reject';
			$notice            = 'batch_rejected';
		} elseif ( 'rollback_batch' === $batch_action || 'force_rollback_batch' === $batch_action ) {
			$force   = ( 'force_rollback_batch' === $batch_action );
			$rb      = $this->logger->rollback_batch( $batch_id, $force );
			$summary = [
				'action'        => 'rollback',
				'batch_id'      => $batch_id,
				'total'         => (int) ( $rb['total'] ?? 0 ),
				'success_count' => (int) ( $rb['reverted_count'] ?? 0 ),
				'failed_count'  => (int) ( ( $rb['conflict_count'] ?? 0 ) + ( $rb['failed_count'] ?? 0 ) ),
				'errors'        => $rb['errors'] ?? [],
			];
			$notice  = 'batch_reverted';
			if ( ! $force && ! empty( $rb['conflict_count'] ) ) {
				$extra['mcp_conflict_batch_id'] = $batch_id;
			}
		} else {
			$this->redirect_back( $tab, '', 'عملیات دسته‌ای نامعتبر است.' );
			return;
		}

		set_transient( 'wp_seo_mcp_bulk_summary_' . get_current_user_id(), $summary, 60 );
		$this->redirect_back( $tab, $notice, '', $extra );
	}

	public function handle_prune_logs(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_prune_logs' );
		$this->ensure_runtime();

		$settings       = get_settings();
		$retention_days = max( 1, (int) ( $settings['log_retention_days'] ?? 90 ) );
		$deleted        = $this->logger->prune_old_logs( $retention_days );

		$this->redirect_back( 'logs', 'logs_pruned', '', [ 'mcp_pruned' => $deleted ] );
	}

	public function handle_save_gsc(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_gsc' );
		$this->ensure_runtime();

		$site_url = isset( $_POST['gsc_site_url'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['gsc_site_url'] ) ) : '';
		$json_raw = '';

		if (
			isset( $_FILES['gsc_json_file']['tmp_name'], $_FILES['gsc_json_file']['error'] )
			&& UPLOAD_ERR_OK === (int) $_FILES['gsc_json_file']['error']
			&& is_uploaded_file( (string) $_FILES['gsc_json_file']['tmp_name'] )
		) {
			$size = (int) ( $_FILES['gsc_json_file']['size'] ?? 0 );
			if ( $size > 32768 ) {
				$this->redirect_back( 'connect', '', 'حجم فایل JSON نباید بیشتر از ۳۲ کیلوبایت باشد.' );
				return;
			}
			$file_content = file_get_contents( (string) $_FILES['gsc_json_file']['tmp_name'] );
			if ( is_string( $file_content ) ) {
				$json_raw = $file_content;
			}
		} elseif ( isset( $_POST['gsc_json_text'] ) ) {
			$json_raw = (string) wp_unslash( $_POST['gsc_json_text'] );
		}

		$res = GSC_Store::save_credentials( $site_url, $json_raw );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'connect', '', $res->get_error_message() );
			return;
		}

		$this->redirect_back( 'connect', 'gsc_saved' );
	}

	public function handle_delete_gsc(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_delete_gsc' );
		$this->ensure_runtime();

		GSC_Store::delete_credentials();
		$this->redirect_back( 'connect', 'gsc_deleted' );
	}

	public function handle_prune_gsc(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_prune_gsc' );
		$this->ensure_runtime();

		$deleted = ( new GSC_Store() )->prune_old_metrics( 180 );
		$this->redirect_back( 'connect', 'gsc_pruned', '', [ 'mcp_pruned' => $deleted ] );
	}

	public function handle_save_branding(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_branding' );
		$this->ensure_runtime();

		Report_Generator::save_branding(
			[
				'agency_name'          => isset( $_POST['agency_name'] ) ? (string) wp_unslash( $_POST['agency_name'] ) : '',
				'client_name'          => isset( $_POST['client_name'] ) ? (string) wp_unslash( $_POST['client_name'] ) : '',
				'agency_logo_url'      => isset( $_POST['agency_logo_url'] ) ? (string) wp_unslash( $_POST['agency_logo_url'] ) : '',
				'accent_color'         => isset( $_POST['accent_color'] ) ? (string) wp_unslash( $_POST['accent_color'] ) : '',
				'footer_note'          => isset( $_POST['footer_note'] ) ? (string) wp_unslash( $_POST['footer_note'] ) : '',
				'hide_plugin_branding' => ! empty( $_POST['hide_plugin_branding'] ),
			]
		);

		$this->redirect_back( 'reports', 'branding_saved' );
	}

	public function handle_export_report(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_export_report' );
		$this->ensure_runtime();

		$report_type = isset( $_REQUEST['report_type'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['report_type'] ) ) : 'executive_health';
		$format      = isset( $_REQUEST['format'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['format'] ) ) : 'html';
		if ( ! in_array( $format, [ 'html', 'csv' ], true ) ) {
			$format = 'html';
		}

		$days  = isset( $_REQUEST['days'] ) ? max( 1, min( 180, absint( $_REQUEST['days'] ) ) ) : 30;
		$limit = isset( $_REQUEST['limit'] ) ? max( 1, min( 100, absint( $_REQUEST['limit'] ) ) ) : 50;

		$res = $this->get_report_generator()->generate(
			$report_type,
			$format,
			[
				'days'  => $days,
				'limit' => $limit,
			]
		);

		if ( is_wp_error( $res ) ) {
			wp_die( esc_html( $res->get_error_message() ) );
		}

		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'X-Content-Type-Options: nosniff' );

			if ( 'csv' === $format ) {
				$raw_name  = (string) ( $res['filename'] ?? 'seo-report.csv' );
				$safe_name = (string) preg_replace( '/[^a-zA-Z0-9._-]/', '-', $raw_name );
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="' . $safe_name . '"' );
			} else {
				header( 'Content-Type: text/html; charset=utf-8' );
			}
		}

		if ( 'csv' === $format ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo (string) ( $res['csv'] ?? '' );
		} else {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo (string) ( $res['html'] ?? '' );
		}

		if ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) || ! WP_SEO_MCP_TEST_MODE ) {
			exit;
		}
	}

	private function ensure_runtime(): void {
		if ( null !== $this->logger && null !== $this->adapter ) {
			return;
		}

		if ( is_callable( $this->runtime_loader ) ) {
			$runtime = call_user_func( $this->runtime_loader );
			if ( is_array( $runtime ) ) {
				if ( null === $this->logger && isset( $runtime['logger'] ) && $runtime['logger'] instanceof Audit_Logger ) {
					$this->logger = $runtime['logger'];
				}
				if ( null === $this->adapter && isset( $runtime['adapter'] ) && $runtime['adapter'] instanceof SEO_Adapter_Interface ) {
					$this->adapter = $runtime['adapter'];
				}
				if ( null === $this->report_generator && isset( $runtime['report_generator'] ) && $runtime['report_generator'] instanceof Report_Generator ) {
					$this->report_generator = $runtime['report_generator'];
				}
				if ( null === $this->registry && isset( $runtime['registry'] ) && $runtime['registry'] instanceof Tool_Registry ) {
					$this->registry = $runtime['registry'];
				}
			}
		}

		if ( null === $this->adapter ) {
			$this->adapter = Native_Adapter::detect_active_adapter();
		}
		if ( null === $this->logger ) {
			$this->logger = new Audit_Logger( $this->adapter );
		}
	}

	private function get_report_generator(): Report_Generator {
		$this->ensure_runtime();
		if ( null === $this->report_generator ) {
			$guard                  = new Guard();
			$indexer                = new Content_Indexer( $guard, $this->adapter );
			$link_engine            = new Internal_Link_Engine( $indexer );
			$this->report_generator = new Report_Generator( $guard, $this->adapter, $this->logger, null, $indexer, $link_engine, new GSC_Store() );
		}
		return $this->report_generator;
	}

	public static function format_diff_value( string $raw ): string {
		if ( '' === $raw ) {
			return '';
		}
		$trimmed = trim( $raw );
		if ( '' !== $trimmed && ( '{' === $trimmed[0] || '[' === $trimmed[0] ) ) {
			$decoded = json_decode( $trimmed, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				$pretty = wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				if ( is_string( $pretty ) ) {
					return $pretty;
				}
			}
		}
		return $raw;
	}

	public function handle_reject_stale(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_reject_stale' );
		$this->ensure_runtime();

		$res = $this->logger->reject_stale_pending( 100 );
		$this->redirect_back( 'queue', 'stale_rejected', '', [ 'mcp_pruned' => (int) ( $res['success_count'] ?? 0 ) ] );
	}

	public function handle_revoke_oauth_client(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		$client_id = isset( $_POST['oauth_client_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['oauth_client_id'] ) ) : '';
		check_admin_referer( 'wp_seo_mcp_revoke_oauth_client_' . $client_id );
		$this->ensure_oauth_loaded();

		if ( '' === $client_id || ! OAuth_Server::revoke_client( $client_id ) ) {
			$this->redirect_back( 'connect', '', 'کلاینت OAuth مورد نظر یافت نشد.' );
			return;
		}
		$this->redirect_back( 'connect', 'oauth_client_revoked' );
	}

	public function handle_prune_oauth(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_prune_oauth' );
		$this->ensure_oauth_loaded();

		$res = OAuth_Server::prune_expired_tokens();
		$cnt = (int) ( $res['pruned_access'] ?? 0 ) + (int) ( $res['pruned_refresh'] ?? 0 );
		$this->redirect_back( 'connect', 'oauth_pruned', '', [ 'mcp_pruned' => $cnt ] );
	}

	private function ensure_oauth_loaded(): void {
		if ( ! class_exists( OAuth_Server::class ) && defined( 'WP_SEO_MCP_DIR' ) && file_exists( WP_SEO_MCP_DIR . 'includes/security/class-oauth-server.php' ) ) {
			require_once WP_SEO_MCP_DIR . 'includes/security/class-oauth-server.php';
		}
	}

	private function ensure_crawler_loaded(): void {
		if ( ! class_exists( AI_Crawler_Governance::class ) && defined( 'WP_SEO_MCP_DIR' ) && file_exists( WP_SEO_MCP_DIR . 'includes/integrations/class-ai-crawler-governance.php' ) ) {
			require_once WP_SEO_MCP_DIR . 'includes/integrations/class-ai-crawler-governance.php';
		}
	}

	private function ensure_webhooks_loaded(): void {
		if ( ! class_exists( Webhook_Dispatcher::class ) && defined( 'WP_SEO_MCP_DIR' ) && file_exists( WP_SEO_MCP_DIR . 'includes/integrations/class-webhook-dispatcher.php' ) ) {
			require_once WP_SEO_MCP_DIR . 'includes/integrations/class-webhook-dispatcher.php';
		}
	}

	/**
	 * تولید چک‌لیست سلامت Endpoint، HTTPS، OAuth Discovery و پروفیل ابزارها.
	 *
	 * @return array<int, array{label: string, ok: bool, detail: string}>
	 */
	private function build_endpoint_health_checks( array $settings, string $endpoint_url, string $provider_name ): array {
		$auth          = new Auth();
		$secure        = $auth->is_secure_transport( $settings );
		$bound_id      = (int) ( $settings['bound_user_id'] ?? 0 );
		$bound_valid   = $bound_id > 0 && false !== get_userdata( $bound_id );
		$profile       = (string) ( $settings['tool_profile'] ?? 'full' );
		$active_tools  = $this->registry ? count( $this->registry->get_definitions() ) : 0;
		$total_tools   = $this->registry ? $this->registry->get_all_registered_count() : 0;
		$cors_list     = Auth::parse_allowed_cors_origins( $settings['allowed_cors_origins'] ?? [] );
		$prm_url       = rtrim( home_url(), '/' ) . '/.well-known/oauth-protected-resource/wp-json/seo-mcp/v1/mcp';

		return [
			[
				'label'  => 'کلید اصلی سرور (Kill Switch)',
				'ok'     => ! empty( $settings['enabled'] ),
				'detail' => ! empty( $settings['enabled'] ) ? 'فعال و آماده پذیرش درخواست' : 'خاموش است (همه درخواست‌ها 503 می‌گیرند)',
			],
			[
				'label'  => 'انتقال امن (HTTPS / Localhost)',
				'ok'     => $secure,
				'detail' => $secure ? 'برقرار است' : 'HTTPS تشخیص داده نشد (درخواست‌های MCP با 403 مسدود می‌شوند)',
			],
			[
				'label'  => 'کاربر متصل‌شده (Bound User)',
				'ok'     => $bound_valid,
				'detail' => $bound_valid ? sprintf( 'کاربر #%d معتبر است', $bound_id ) : 'تنظیم نشده یا نامعتبر است (برای عملیات نوشتن الزامی است)',
			],
			[
				'label'  => 'آداپتور سئو و ریدایرکت',
				'ok'     => true,
				'detail' => sprintf( 'آداپتور فعال: %s | Endpoint: %s', strtoupper( $provider_name ), $endpoint_url ),
			],
			[
				'label'  => 'OAuth 2.1 Discovery (RFC 9728)',
				'ok'     => $secure,
				'detail' => $prm_url,
			],
			[
				'label'  => 'پروفیل ابزارها و سیاست CORS',
				'ok'     => true,
				'detail' => sprintf(
					'پروفیل: %s (%d از %d ابزار فعال) | CORS: %s',
					$profile,
					$active_tools,
					$total_tools,
					empty( $cors_list ) ? 'همه دامنه‌ها (*)' : implode( ', ', $cors_list )
				),
			],
		];
	}

	/**
	 * تولید قطعه تنظیمات JSON آماده برای اتصال کلاینت‌های رایج MCP.
	 *
	 * @return array<string, array{title: string, hint: string, json: string}>
	 */
	private function build_client_config_snippets( string $endpoint_url ): array {
		$claude_json = (string) wp_json_encode(
			[
				'mcpServers' => [
					'wp-seo-mcp' => [
						'type' => 'http',
						'url'  => $endpoint_url,
					],
				],
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		$cursor_json = (string) wp_json_encode(
			[
				'mcpServers' => [
					'wp-seo-mcp' => [
						'url'     => $endpoint_url,
						'headers' => [
							'Authorization' => 'Bearer YOUR_SCOPED_TOKEN',
						],
					],
				],
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		$gemini_json = (string) wp_json_encode(
			[
				'mcpServers' => [
					'wp-seo-mcp' => [
						'httpUrl' => $endpoint_url,
						'headers' => [
							'Authorization' => 'Bearer YOUR_SCOPED_TOKEN',
						],
					],
				],
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return [
			'claude' => [
				'title' => 'Claude Desktop / Claude Code (OAuth 2.1)',
				'hint'  => 'با OAuth 2.1 + PKCE به‌صورت خودکار لاگین می‌شود.',
				'json'  => $claude_json,
			],
			'cursor' => [
				'title' => 'Cursor / VS Code (.mcp.json)',
				'hint'  => 'مقدار YOUR_SCOPED_TOKEN را با توکن با اسکوپ جایگزین کنید.',
				'json'  => $cursor_json,
			],
			'gemini' => [
				'title' => 'Gemini CLI / Developer Mode',
				'hint'  => 'در Developer Mode می‌توانید فقط URL را بدهید تا با OAuth متصل شود، یا از توکن Bearer استفاده کنید.',
				'json'  => $gemini_json,
			],
		];
	}

	private function redirect_back( string $tab, string $notice = '', string $error = '', array $extra = [] ): void {
		$resolved_tab = $tab;
		if ( 'queue' === $tab ) {
			$resolved_tab  = 'activity';
			$extra['view'] = $extra['view'] ?? 'pending';
		} elseif ( 'logs' === $tab ) {
			$resolved_tab  = 'activity';
			$extra['view'] = $extra['view'] ?? 'history';
		}

		$args = array_merge(
			[
				'page' => self::PAGE_SLUG,
				'tab'  => $resolved_tab,
			],
			$extra
		);

		if ( '' !== $notice ) {
			$args['mcp_notice'] = $notice;
		}
		if ( '' !== $error ) {
			$args['mcp_error'] = $error;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		if ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) || ! WP_SEO_MCP_TEST_MODE ) {
			exit;
		}
	}

	public function handle_activate_license(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'wp-seo-mcp' ) );
		}
		check_admin_referer( 'wp_seo_mcp_license_nonce' );
		$this->ensure_runtime();

		$raw_key = isset( $_POST['license_key'] ) ? trim( (string) wp_unslash( $_POST['license_key'] ) ) : '';
		$res     = \WP_SEO_MCP\Security\License_Manager::activate( $raw_key );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'settings', '', $res->get_error_message() );
			return;
		}

		$this->redirect_back( 'settings', 'لایسنس با موفقیت برای این دامنه فعال شد.' );
	}

	public function handle_recheck_license(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'wp-seo-mcp' ) );
		}
		check_admin_referer( 'wp_seo_mcp_license_nonce' );
		$this->ensure_runtime();

		$res = \WP_SEO_MCP\Security\License_Manager::validate( true );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'settings', '', $res->get_error_message() );
			return;
		}

		$this->redirect_back( 'settings', 'وضعیت لایسنس به‌روزرسانی شد: ' . \WP_SEO_MCP\Security\License_Manager::get_effective_status() );
	}

	public function handle_deactivate_license(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'wp-seo-mcp' ) );
		}
		check_admin_referer( 'wp_seo_mcp_license_nonce' );
		$this->ensure_runtime();

		\WP_SEO_MCP\Security\License_Manager::deactivate();
		$this->redirect_back( 'settings', 'لایسنس از این سایت غیرفعال و پاک‌سازی شد.' );
	}

	public function handle_save_serper(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_serper' );
		$this->ensure_runtime();

		$api_key   = isset( $_POST['serper_api_key'] ) ? trim( (string) wp_unslash( $_POST['serper_api_key'] ) ) : '';
		$daily_cap = isset( $_POST['serper_daily_cap'] ) ? max( 1, min( 10000, absint( $_POST['serper_daily_cap'] ) ) ) : Serper_Provider::DEFAULT_DAILY_CAP;
		$provider  = new Serper_Provider();
		$res       = $provider->save_credentials( $api_key, [ 'daily_cap' => $daily_cap, 'enabled' => true ] );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'keywords', '', $res->get_error_message() );
			return;
		}
		$this->redirect_back( 'keywords', 'serper_saved' );
	}

	public function handle_delete_serper(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_delete_serper' );
		( new Serper_Provider() )->delete_credentials();
		$this->redirect_back( 'keywords', 'serper_deleted' );
	}

	public function handle_save_dataforseo(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_dataforseo' );
		$this->ensure_runtime();

		$login    = isset( $_POST['df_login'] ) ? trim( (string) wp_unslash( $_POST['df_login'] ) ) : '';
		$password = isset( $_POST['df_password'] ) ? trim( (string) wp_unslash( $_POST['df_password'] ) ) : '';
		$provider = new DataForSEO_Provider();
		$res      = $provider->save_credentials( $login, $password, [ 'enabled' => true ] );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'keywords', '', $res->get_error_message() );
			return;
		}
		$this->redirect_back( 'keywords', 'dataforseo_saved' );
	}

	public function handle_delete_dataforseo(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_delete_dataforseo' );
		( new DataForSEO_Provider() )->delete_credentials();
		$this->redirect_back( 'keywords', 'dataforseo_deleted' );
	}

	public function handle_toggle_perf_kill_switch(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_toggle_perf_kill_switch' );
		$this->ensure_runtime();

		$mode = isset( $_POST['kill_switch_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['kill_switch_action'] ) ) : 'activate';
		if ( 'deactivate' === $mode ) {
			\WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::deactivate_kill_switch();
			$this->redirect_back( 'settings', 'perf_kill_switch_off' );
			return;
		}
		\WP_SEO_MCP\Performance\Perf_Runtime_Tweaks::activate_kill_switch();
		$this->redirect_back( 'settings', 'perf_kill_switch_on' );
	}

	public function handle_save_psi_key(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_psi_key' );
		$this->ensure_runtime();

		$api_key = isset( $_POST['psi_api_key'] ) ? trim( (string) wp_unslash( $_POST['psi_api_key'] ) ) : '';
		$res     = \WP_SEO_MCP\Tools\Tool_CWV::save_api_key( $api_key );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'settings', '', $res->get_error_message() );
			return;
		}
		$this->redirect_back( 'settings', 'psi_key_saved' );
	}

	public function handle_delete_psi_key(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_delete_psi_key' );
		$this->ensure_runtime();

		\WP_SEO_MCP\Tools\Tool_CWV::delete_api_key();
		$this->redirect_back( 'settings', 'psi_key_deleted' );
	}

	public function handle_save_cloudflare(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_save_cloudflare' );
		$this->ensure_runtime();

		$token   = isset( $_POST['cf_api_token'] ) ? trim( (string) wp_unslash( $_POST['cf_api_token'] ) ) : '';
		$zone_id = isset( $_POST['cf_zone_id'] ) ? trim( (string) wp_unslash( $_POST['cf_zone_id'] ) ) : '';
		$res     = \WP_SEO_MCP\Performance\Cloudflare_BYOK_Client::save_credentials( $token, $zone_id, true );
		if ( is_wp_error( $res ) ) {
			$this->redirect_back( 'settings', '', $res->get_error_message() );
			return;
		}
		$this->redirect_back( 'settings', 'cloudflare_saved' );
	}

	public function handle_delete_cloudflare(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_delete_cloudflare' );
		$this->ensure_runtime();

		\WP_SEO_MCP\Performance\Cloudflare_BYOK_Client::delete_credentials();
		$this->redirect_back( 'settings', 'cloudflare_deleted' );
	}

	public function handle_export_keywords(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'wp_seo_mcp_export_keywords' );
		$this->ensure_runtime();

		$format = isset( $_REQUEST['format'] ) ? sanitize_key( (string) wp_unslash( $_REQUEST['format'] ) ) : 'csv';
		if ( ! in_array( $format, [ 'csv', 'json' ], true ) ) {
			$format = 'csv';
		}

		$data = $this->build_keywords_workspace_data( true );
		$rows = (array) ( $data['filtered_rows'] ?? [] );

		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'X-Content-Type-Options: nosniff' );
			if ( 'json' === $format ) {
				header( 'Content-Type: application/json; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="wp-seo-mcp-keywords.json"' );
			} else {
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="wp-seo-mcp-keywords.csv"' );
			}
		}

		if ( 'json' === $format ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo (string) wp_json_encode(
				[
					'mode'           => $data['mode'],
					'filters'        => $data['filters'],
					'total'          => count( $rows ),
					'rows'           => $rows,
					'cluster_packet' => $data['cluster_packet'],
				],
				JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
			);
		} else {
			$csv = "\xEF\xBB\xBF" . "Keyword,Intent,Funnel,PageType,MappingStatus,Action,OpportunityScore,Confidence,SERPResistance,Impressions,Position,TargetURL\n";
			foreach ( $rows as $r ) {
				$cells = [
					(string) ( $r['keyword'] ?? '' ),
					(string) ( $r['intent'] ?? '' ),
					(string) ( $r['funnel_stage'] ?? '' ),
					(string) ( $r['expected_page_type'] ?? '' ),
					(string) ( $r['mapping_status'] ?? '' ),
					(string) ( $r['recommended_action'] ?? '' ),
					(string) ( $r['opportunity_score'] ?? '' ),
					(string) ( $r['confidence'] ?? '' ),
					isset( $r['serp_content_resistance'] ) && null !== $r['serp_content_resistance'] ? (string) $r['serp_content_resistance'] : '',
					(string) ( $r['impressions'] ?? 0 ),
					isset( $r['position'] ) && null !== $r['position'] ? (string) $r['position'] : '',
					(string) ( $r['target_url'] ?? '' ),
				];
				$escaped = array_map(
					static function ( string $val ): string {
						if ( '' !== $val && in_array( $val[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
							$val = "'" . $val;
						}
						return '"' . str_replace( '"', '""', $val ) . '"';
					},
					$cells
				);
				$csv .= implode( ',', $escaped ) . "\n";
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $csv;
		}

		if ( ! defined( 'WP_SEO_MCP_TEST_MODE' ) || ! WP_SEO_MCP_TEST_MODE ) {
			exit;
		}
	}

	private function get_keyword_engine(): Keyword_Intelligence_Engine {
		$this->ensure_runtime();
		if ( null === $this->kw_engine ) {
			$guard           = new Guard( new Auth(), $this->adapter );
			$indexer         = new Content_Indexer( $guard, $this->adapter );
			$gsc_store       = new GSC_Store();
			$preflight       = new Preflight_Analyzer( $this->adapter, $guard, $indexer, $gsc_store );
			$comp_engine     = new Competitor_Intelligence_Engine( $guard, $this->adapter );
			$this->kw_engine = new Keyword_Intelligence_Engine( $gsc_store, $indexer, $this->adapter, $preflight, $comp_engine );
		}
		return $this->kw_engine;
	}

	private function get_byok_manager(): BYOK_Provider_Manager {
		if ( null === $this->byok_manager ) {
			$this->byok_manager = new BYOK_Provider_Manager();
			$this->byok_manager->register_provider( new Serper_Provider() );
			$this->byok_manager->register_provider( new DataForSEO_Provider() );
		}
		return $this->byok_manager;
	}

	/**
	 * Build Keyword Research Workspace state via service layer (zero duplicated SEO logic).
	 *
	 * @return array<string, mixed>
	 */
	private function build_keywords_workspace_data( bool $from_request = false ): array {
		$src = $from_request ? $_REQUEST : $_GET;

		$mode = isset( $src['kw_mode'] ) ? sanitize_key( (string) wp_unslash( $src['kw_mode'] ) ) : 'mine_gsc_gaps';
		if ( ! in_array( $mode, [ 'mine_gsc_gaps', 'quick_wins', 'expand_seed', 'analyze_cluster' ], true ) ) {
			$mode = 'mine_gsc_gaps';
		}

		$seed          = isset( $src['kw_seed'] ) ? trim( sanitize_text_field( (string) wp_unslash( $src['kw_seed'] ) ) ) : '';
		$intent_filter = isset( $src['kw_intent'] ) ? sanitize_key( (string) wp_unslash( $src['kw_intent'] ) ) : '';
		$funnel_filter = isset( $src['kw_funnel'] ) ? sanitize_key( (string) wp_unslash( $src['kw_funnel'] ) ) : '';
		$action_filter = isset( $src['kw_action'] ) ? sanitize_key( (string) wp_unslash( $src['kw_action'] ) ) : '';
		$batch_id      = isset( $src['impact_batch_id'] ) ? sanitize_key( (string) wp_unslash( $src['impact_batch_id'] ) ) : '';
		$impact_days   = isset( $src['impact_days'] ) ? max( 7, min( 60, absint( $src['impact_days'] ) ) ) : 30;

		$engine         = $this->get_keyword_engine();
		$byok_manager   = $this->get_byok_manager();
		$raw_result     = null;
		$cluster_packet = null;
		$rows           = [];
		$error_message  = '';

		if ( 'mine_gsc_gaps' === $mode ) {
			$raw_result = $engine->mine_gsc_gaps( [ 'days' => 28, 'min_impressions' => 10, 'limit' => 50 ] );
		} elseif ( 'quick_wins' === $mode ) {
			$raw_result = $engine->quick_wins( [ 'days' => 28, 'min_impressions' => 10, 'limit' => 50 ] );
		} elseif ( 'expand_seed' === $mode && '' !== $seed ) {
			$raw_result = $engine->expand_seed( [ 'seed' => $seed, 'mode' => 'modifiers' ] );
		} elseif ( 'analyze_cluster' === $mode && '' !== $seed ) {
			$serp_data = null;
			$serp_prov = $byok_manager->get_provider_for_capability( 'serp' );
			if ( null !== $serp_prov ) {
				$lang     = preg_match( '/\p{Arabic}/u', $seed ) ? 'fa' : 'en';
				$serp_res = $serp_prov->get_serp_overview( $seed, $lang, 'fa' === $lang ? 2364 : 2840 );
				if ( ! is_wp_error( $serp_res ) && is_array( $serp_res ) ) {
					$serp_data = $serp_res;
				}
			}
			$raw_result     = $engine->analyze_cluster( [ 'keyword' => $seed, 'serp_data' => $serp_data ] );
			$cluster_packet = is_array( $raw_result ) ? $raw_result : null;
		}

		if ( is_wp_error( $raw_result ) ) {
			$error_message = $raw_result->get_error_message();
		} elseif ( is_array( $raw_result ) ) {
			if ( 'quick_wins' === $mode ) {
				foreach ( (array) ( $raw_result['opportunities'] ?? [] ) as $op ) {
					$rows[] = [
						'keyword'                 => (string) ( $op['keyword'] ?? '' ),
						'intent'                  => (string) ( $op['intent'] ?? '' ),
						'funnel_stage'            => (string) ( $op['funnel_stage'] ?? '' ),
						'expected_page_type'      => (string) ( $op['expected_page_type'] ?? '' ),
						'mapping_status'          => (string) ( $op['mapping_status'] ?? '' ),
						'recommended_action'      => (string) ( $op['recommended_action'] ?? 'optimize_existing' ),
						'opportunity_score'       => (int) ( $op['opportunity_score'] ?? 0 ),
						'confidence'              => (string) ( $op['confidence'] ?? 'low' ),
						'serp_content_resistance' => $op['serp_content_resistance'] ?? null,
						'impressions'             => (int) ( $op['impressions'] ?? 0 ),
						'position'                => $op['position'] ?? null,
						'target_url'              => (string) ( $op['url'] ?? '' ),
						'evidence'                => (array) ( $op['evidence'] ?? [] ),
						'intent_mismatch'         => ! empty( $op['woo_signals']['intent_mismatch'] ),
					];
				}
			} elseif ( 'analyze_cluster' === $mode && null !== $cluster_packet ) {
				$rows[] = [
					'keyword'                 => (string) ( $cluster_packet['keyword_profile']['raw'] ?? $seed ),
					'intent'                  => (string) ( $cluster_packet['keyword_profile']['intent'] ?? '' ),
					'funnel_stage'            => (string) ( $cluster_packet['keyword_profile']['funnel_stage'] ?? '' ),
					'expected_page_type'      => (string) ( $cluster_packet['keyword_profile']['expected_page_type'] ?? '' ),
					'mapping_status'          => (string) ( $cluster_packet['site_strategy']['mapping_status'] ?? '' ),
					'recommended_action'      => (string) ( $cluster_packet['site_strategy']['recommended_action'] ?? '' ),
					'opportunity_score'       => (int) ( $cluster_packet['scoring']['opportunity_score'] ?? 0 ),
					'confidence'              => (string) ( $cluster_packet['scoring']['confidence'] ?? '' ),
					'serp_content_resistance' => $cluster_packet['scoring']['serp_content_resistance'] ?? null,
					'impressions'             => (int) ( $cluster_packet['site_strategy']['gsc_metrics']['impressions'] ?? 0 ),
					'position'                => $cluster_packet['site_strategy']['gsc_metrics']['position'] ?? null,
					'target_url'              => (string) ( $cluster_packet['site_strategy']['target_page']['url_path'] ?? '' ),
					'evidence'                => (array) ( $cluster_packet['scoring']['evidence'] ?? [] ),
					'intent_mismatch'         => ! empty( $cluster_packet['site_strategy']['intent_mismatch'] ),
				];
			} else {
				foreach ( (array) ( $raw_result['clusters'] ?? [] ) as $cl ) {
					$rows[] = [
						'keyword'                 => (string) ( $cl['pillar_keyword'] ?? '' ),
						'intent'                  => (string) ( $cl['intent'] ?? '' ),
						'funnel_stage'            => (string) ( $cl['funnel_stage'] ?? '' ),
						'expected_page_type'      => (string) ( $cl['expected_page_type'] ?? '' ),
						'mapping_status'          => (string) ( $cl['mapping_status'] ?? '' ),
						'recommended_action'      => (string) ( $cl['recommended_action'] ?? $cl['action'] ?? '' ),
						'opportunity_score'       => (int) ( $cl['opportunity_score'] ?? 0 ),
						'confidence'              => (string) ( $cl['score_confidence'] ?? $cl['confidence'] ?? '' ),
						'serp_content_resistance' => $cl['serp_content_resistance'] ?? null,
						'impressions'             => (int) ( $cl['impressions'] ?? ( $cl['gsc_metrics']['impressions'] ?? 0 ) ),
						'position'                => $cl['position'] ?? ( $cl['gsc_metrics']['position'] ?? null ),
						'target_url'              => (string) ( $cl['target_url'] ?? ( $cl['matched_posts'][0]['url_path'] ?? '' ) ),
						'evidence'                => (array) ( $cl['evidence'] ?? [] ),
						'intent_mismatch'         => ! empty( $cl['intent_mismatch'] ) || ! empty( $cl['woo_signals']['intent_mismatch'] ),
					];
				}
			}
		}

		$filtered_rows = array_values(
			array_filter(
				$rows,
				static function ( array $r ) use ( $intent_filter, $funnel_filter, $action_filter ): bool {
					if ( '' !== $intent_filter && (string) ( $r['intent'] ?? '' ) !== $intent_filter ) {
						return false;
					}
					if ( '' !== $funnel_filter && (string) ( $r['funnel_stage'] ?? '' ) !== $funnel_filter ) {
						return false;
					}
					if ( '' !== $action_filter && (string) ( $r['recommended_action'] ?? '' ) !== $action_filter ) {
						return false;
					}
					return true;
				}
			)
		);

		$recent_batches = [];
		if ( null !== $this->logger ) {
			foreach ( $this->logger->get_logs( 50, Audit_Logger::STATUS_APPLIED ) as $log_row ) {
				$bid = (string) ( $log_row['batch_id'] ?? '' );
				if ( '' !== $bid && ! isset( $recent_batches[ $bid ] ) ) {
					$recent_batches[ $bid ] = [
						'batch_id'   => $bid,
						'created_at' => (string) ( $log_row['created_at'] ?? '' ),
					];
				}
			}
		}

		$impact_report = null;
		if ( '' !== $batch_id ) {
			$rep = $this->get_report_generator()->generate(
				'measure_batch_impact',
				'json',
				[
					'batch_id' => $batch_id,
					'days'     => $impact_days,
				]
			);
			if ( ! is_wp_error( $rep ) && is_array( $rep ) ) {
				$impact_report = $rep;
			}
		}

		return [
			'mode'           => $mode,
			'seed'           => $seed,
			'filters'        => [
				'intent' => $intent_filter,
				'funnel' => $funnel_filter,
				'action' => $action_filter,
			],
			'rows'           => $rows,
			'filtered_rows'  => $filtered_rows,
			'cluster_packet' => $cluster_packet,
			'error_message'  => $error_message,
			'byok_statuses'  => $byok_manager->get_all_statuses(),
			'recent_batches' => array_values( $recent_batches ),
			'impact_batch'   => $batch_id,
			'impact_days'    => $impact_days,
			'impact_report'  => $impact_report,
		];
	}
}
