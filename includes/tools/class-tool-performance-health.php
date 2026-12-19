<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Snapshot_Store;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Perf_Cache_Bridge;
use WP_SEO_MCP\Performance\Perf_Server_Auditor;
use WP_SEO_MCP\Performance\Perf_Watchdog_Correlator;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consolidated read-only MCP tool for server/PHP/OPcache, database autoload/bloat,
 * WP-Cron/Action Scheduler, cache stack & config advisor, TTFB probe, and WooCommerce cache checks.
 */
class Tool_Performance_Health {

	private Guard $guard;
	private Perf_Server_Auditor $server_auditor;
	private Perf_Cache_Bridge $cache_bridge;
	private Snapshot_Store $snapshots;
	private ?Audit_Logger $logger;
	private ?GSC_Store $gsc_store;
	private ?Webhook_Dispatcher $webhooks;

	public function __construct(
		Guard $guard,
		?Perf_Server_Auditor $server_auditor = null,
		?Perf_Cache_Bridge $cache_bridge = null,
		?Snapshot_Store $snapshots = null,
		?Audit_Logger $logger = null,
		?GSC_Store $gsc_store = null,
		?Webhook_Dispatcher $webhooks = null
	) {
		$this->guard          = $guard;
		$this->server_auditor = $server_auditor ?? new Perf_Server_Auditor();
		$this->cache_bridge   = $cache_bridge ?? new Perf_Cache_Bridge();
		$this->snapshots      = $snapshots ?? new Snapshot_Store();
		$this->logger         = $logger;
		$this->gsc_store      = $gsc_store;
		$this->webhooks       = $webhooks;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'audit_performance_health',
			'Audit server/PHP/OPcache/Object-Cache environment, wp_options autoload bloat, database bloat, WP-Cron & Action Scheduler queues, cache-plugin config conflicts, TTFB/compression, and WooCommerce transactional cache exclusions.',
			[
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [
							'full_summary',
							'server_php',
							'database_bloat',
							'cron_and_queues',
							'cache_and_config',
							'ttfb_probe',
							'woocommerce_cache_check',
							'correlate_changes',
							'dual_watchdog',
						],
						'description' => 'Performance diagnostic action to execute.',
					],
					'url'             => [
						'type'        => 'string',
						'description' => 'Optional same-site URL for ttfb_probe (defaults to home_url).',
					],
					'post_id'         => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Optional post ID whose permalink is probed by ttfb_probe.',
					],
					'top_limit'       => [
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 30,
						'default'     => 20,
						'description' => 'Number of top autoloaded wp_options rows to return for database_bloat (1..30, default 20).',
					],
					'days'            => [
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 90,
						'default'     => 14,
						'description' => 'Lookback window in days for correlate_changes (1..90, default 14).',
					],
					'dispatch_webhook' => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'When true and regressions found, dual_watchdog enqueues perf.regression_detected webhook.',
					],
					'record_snapshot' => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'When true, persists the diagnostic summary to Snapshot_Store (perf_health).',
					],
				],
				'required'             => [ 'action' ],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			],
			'read_only'
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$action          = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$top_limit       = max( 1, min( 30, (int) ( $args['top_limit'] ?? 20 ) ) );
		$record_snapshot = ! empty( $args['record_snapshot'] );
		$settings        = function_exists( '\\WP_SEO_MCP\\get_settings' ) ? \WP_SEO_MCP\get_settings() : [];
		$module_enabled  = ! empty( $settings['enable_performance_module'] );

		switch ( $action ) {
			case 'server_php':
				$data = $this->server_auditor->audit_environment();
				break;

			case 'database_bloat':
				$data = $this->server_auditor->audit_database_health( $top_limit );
				break;

			case 'cron_and_queues':
				$data = $this->server_auditor->audit_cron_and_queues();
				break;

			case 'cache_and_config':
				$data = $this->cache_bridge->audit_cache_config_translator();
				break;

			case 'ttfb_probe':
				$target_url = $this->resolve_probe_url( $args );
				if ( is_wp_error( $target_url ) ) {
					return $target_url;
				}
				$data = $this->cache_bridge->probe_ttfb_and_cache( $target_url );
				break;

			case 'woocommerce_cache_check':
				$data = $this->cache_bridge->audit_woocommerce_cache_exclusions();
				break;

			case 'correlate_changes':
				$logger = $this->logger ?? new Audit_Logger( \WP_SEO_MCP\Adapters\Native_Adapter::detect_active_adapter() );
				$data   = ( new Perf_Watchdog_Correlator( $logger, $this->snapshots, $this->gsc_store, $this->webhooks ) )->correlate_changes( $args );
				break;

			case 'dual_watchdog':
				$logger = $this->logger ?? new Audit_Logger( \WP_SEO_MCP\Adapters\Native_Adapter::detect_active_adapter() );
				$data   = ( new Perf_Watchdog_Correlator( $logger, $this->snapshots, $this->gsc_store, $this->webhooks ) )->run_dual_watchdog( $args );
				break;

			case 'full_summary':
				$target_url = $this->resolve_probe_url( $args );
				if ( is_wp_error( $target_url ) ) {
					$target_url = home_url( '/' );
				}
				$env   = $this->server_auditor->audit_environment();
				$db    = $this->server_auditor->audit_database_health( $top_limit );
				$cron  = $this->server_auditor->audit_cron_and_queues();
				$cache = $this->cache_bridge->audit_cache_config_translator();
				$ttfb  = $this->cache_bridge->probe_ttfb_and_cache( $target_url );
				$woo   = $this->cache_bridge->audit_woocommerce_cache_exclusions();

				$findings = array_merge(
					$env['findings'] ?? [],
					$db['findings'] ?? [],
					$cron['findings'] ?? [],
					$cache['findings'] ?? [],
					$ttfb['findings'] ?? [],
					$woo['findings'] ?? []
				);

				$data = [
					'server_php'              => $env,
					'database_bloat'          => $db,
					'cron_and_queues'         => $cron,
					'cache_and_config'        => $cache,
					'ttfb_probe'              => $ttfb,
					'woocommerce_cache_check' => $woo,
					'findings'                => $findings,
				];
				break;

			default:
				return new WP_Error(
					'mcp_invalid_action',
					'Invalid action. Use full_summary, server_php, database_bloat, cron_and_queues, cache_and_config, ttfb_probe, or woocommerce_cache_check.'
				);
		}

		$result = array_merge(
			[
				'action'                    => $action,
				'performance_module_enabled' => $module_enabled,
			],
			$data
		);

		if ( $record_snapshot ) {
			$active_plugins = array_values( array_map( 'strval', (array) get_option( 'active_plugins', [] ) ) );
			$stylesheet     = (string) get_option( 'stylesheet', '' );
			$wp_version     = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
			$env_fp         = [
				'active_plugins' => $active_plugins,
				'stylesheet'     => $stylesheet,
				'wp_version'     => $wp_version,
				'php_version'    => PHP_VERSION,
			];
			$result['active_plugins']          = $active_plugins;
			$result['stylesheet']              = $stylesheet;
			$result['wp_version']              = $wp_version;
			$result['php_version']             = PHP_VERSION;
			$result['environment_fingerprint'] = $env_fp;

			$target_key = 'full_summary' === $action ? 'site_perf_summary' : 'perf_' . $action;
			$snap_id    = $this->snapshots->save(
				Snapshot_Store::TYPE_PERF_HEALTH,
				$target_key,
				$result,
				(int) ( $args['post_id'] ?? 0 )
			);
			$result['snapshot_id'] = $snap_id;
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return string|WP_Error
	 */
	private function resolve_probe_url( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$link = get_permalink( $post_id );
			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}

		$raw_url = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';
		return '' !== $raw_url ? $raw_url : home_url( '/' );
	}
}
