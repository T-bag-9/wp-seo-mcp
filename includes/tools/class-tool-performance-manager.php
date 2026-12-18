<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Safe_HTTP_Probe;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Performance\Cloudflare_BYOK_Client;
use WP_SEO_MCP\Performance\Perf_Runtime_Tweaks;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consolidated write MCP tool for opt-in frontend performance runtime tweaks,
 * Speculation Rules, preflight conflict checks, 5xx smoke-probe auto-rollback, and emergency kill-switch.
 */
class Tool_Performance_Manager {

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_performance_optimizations',
			'Inspect, preview, safely apply (via Mutation_Bus + 5xx smoke probe auto-rollback), or emergency-halt (kill-switch) opt-in frontend performance tweaks and Speculation Rules.',
			[
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => [
					'action' => [
						'type'        => 'string',
						'enum'        => [
							'get_tweaks',
							'preview_tweaks',
							'apply_tweaks',
							'activate_kill_switch',
							'deactivate_kill_switch',
							'cloudflare_status',
							'cloudflare_purge',
						],
						'description' => 'Performance management action to perform.',
					],
					'urls'   => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'Optional list of URLs to purge for cloudflare_purge (max 30).',
					],
					'purge_all' => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'When true, purges the entire Cloudflare zone cache for cloudflare_purge.',
					],
					'tweaks' => [
						'type'        => 'object',
						'description' => 'Partial or full performance tweaks object (disable_emojis, disable_oembed_discovery, disable_dashicons_guests, wc_disable_cart_fragments_non_shop, speculation_rules_enabled, speculation_eagerness, speculation_mode, speculation_extra_excludes, lcp_fix_above_fold, lcp_image_preload_url, disable_elementor_google_fonts, force_font_display_swap, conditional_dequeue_rules).',
					],
				],
				'required'             => [ 'action' ],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			],
			'technical_admin'
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		if ( 'get_tweaks' === $action ) {
			$scope = $this->guard->require_scope( 'read_only' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			$current = Perf_Runtime_Tweaks::get_tweaks();
			return [
				'action'              => 'get_tweaks',
				'safe_mode_active'    => Perf_Runtime_Tweaks::is_safe_mode_active(),
				'tweaks'              => $current,
				'preflight_conflicts' => Perf_Runtime_Tweaks::check_preflight_conflicts( $current ),
			];
		}

		if ( 'cloudflare_status' === $action ) {
			$scope = $this->guard->require_scope( 'read_only' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			$status = Cloudflare_BYOK_Client::get_status();
			$zone   = ! empty( $status['configured'] ) ? ( new Cloudflare_BYOK_Client() )->get_zone_cache_status() : null;
			return [
				'action'      => 'cloudflare_status',
				'status'      => $status,
				'zone_status' => is_wp_error( $zone ) ? [ 'error' => $zone->get_error_message() ] : $zone,
			];
		}

		if ( 'preview_tweaks' === $action ) {
			$scope = $this->guard->require_scope( 'read_only' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			$current  = Perf_Runtime_Tweaks::get_tweaks();
			$incoming = isset( $args['tweaks'] ) && is_array( $args['tweaks'] ) ? $args['tweaks'] : [];
			$proposed = Perf_Runtime_Tweaks::sanitize_tweaks( $incoming, $current );
			return [
				'action'                   => 'preview_tweaks',
				'current_tweaks'           => $current,
				'proposed_tweaks'          => $proposed,
				'preflight_conflicts'      => Perf_Runtime_Tweaks::check_preflight_conflicts( $proposed ),
				'speculation_rules_preview' => ! empty( $proposed['speculation_rules_enabled'] )
					? Perf_Runtime_Tweaks::build_speculation_rules_payload( $proposed )
					: null,
			];
		}

		$scope = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error(
				'mcp_read_only_mode',
				'Server is in read_only mode. Switch execution_mode to staging or live_safe to apply performance tweaks.'
			);
		}

		if ( 'cloudflare_purge' === $action ) {
			$cf = new Cloudflare_BYOK_Client();
			if ( ! empty( $args['purge_all'] ) ) {
				return $cf->purge_everything();
			}
			$urls = isset( $args['urls'] ) && is_array( $args['urls'] ) ? $args['urls'] : [];
			return $cf->purge_urls( $urls );
		}

		if ( 'activate_kill_switch' === $action || 'deactivate_kill_switch' === $action ) {
			$enable_ks = 'activate_kill_switch' === $action;
			$old       = Perf_Runtime_Tweaks::get_tweaks();
			ksort( $old );
			$old_json  = (string) wp_json_encode( $old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$new_json  = (string) wp_json_encode( [ 'kill_switch' => $enable_ks ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			$exec = $this->logger->execute_live_mutation(
				'manage_performance_optimizations',
				0,
				'perf:kill_switch',
				$old_json,
				$new_json
			);
			if ( is_wp_error( $exec ) ) {
				return $exec;
			}

			return [
				'action'           => $action,
				'status'           => 'applied',
				'log_id'           => $exec['log_id'] ?? 0,
				'safe_mode_active' => Perf_Runtime_Tweaks::is_safe_mode_active(),
				'tweaks'           => Perf_Runtime_Tweaks::get_tweaks(),
			];
		}

		if ( 'apply_tweaks' === $action ) {
			$incoming = isset( $args['tweaks'] ) && is_array( $args['tweaks'] ) ? $args['tweaks'] : [];
			if ( empty( $incoming ) ) {
				return new WP_Error( 'mcp_invalid_tweaks', 'Provide a non-empty tweaks object for apply_tweaks.' );
			}

			$current  = Perf_Runtime_Tweaks::get_tweaks();
			ksort( $current );
			$proposed = Perf_Runtime_Tweaks::sanitize_tweaks( $incoming, $current );
			ksort( $proposed );

			$old_json = (string) wp_json_encode( $current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$new_json = (string) wp_json_encode( $proposed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			$is_high_risk = ! empty( $incoming['wc_disable_cart_fragments_non_shop'] )
				|| ! empty( $incoming['conditional_dequeue_rules'] )
				|| ( isset( $incoming['speculation_mode'] ) && 'prerender' === $incoming['speculation_mode'] );

			if ( 'staging' === $this->guard->get_execution_mode() || $is_high_risk ) {
				$log_id = $this->logger->record(
					'manage_performance_optimizations',
					0,
					'perf:tweak',
					$old_json,
					$new_json,
					Audit_Logger::STATUS_PENDING,
					[ 'risk_level' => $is_high_risk ? Guard::RISK_HIGH : Guard::RISK_LOW ]
				);
				return [
					'action'              => 'apply_tweaks',
					'status'              => 'staged_for_approval',
					'risk_level'          => $is_high_risk ? 'high' : 'low',
					'log_id'              => $log_id,
					'proposed_tweaks'     => $proposed,
					'preflight_conflicts' => Perf_Runtime_Tweaks::check_preflight_conflicts( $proposed ),
				];
			}

			$exec = $this->logger->execute_live_mutation(
				'manage_performance_optimizations',
				0,
				'perf:tweak',
				$old_json,
				$new_json
			);
			if ( is_wp_error( $exec ) ) {
				return $exec;
			}

			$log_id          = (int) ( $exec['log_id'] ?? 0 );
			$probe           = Safe_HTTP_Probe::probe( home_url( '/' ), [ 'same_site_only' => true, 'timeout' => 5 ] );
			$auto_rolled_back = false;
			$probe_state     = (string) ( $probe['state'] ?? 'unknown' );

			if ( (int) ( $probe['http_status'] ?? 0 ) >= 500 ) {
				$this->logger->rollback( $log_id, true );
				$auto_rolled_back = true;
				$probe_state      = 'http_5xx_rolled_back';
			} elseif ( Safe_HTTP_Probe::STATE_LOOPBACK_BLOCKED === $probe_state ) {
				$probe_state = 'unverified_loopback_blocked';
			}

			return [
				'action'              => 'apply_tweaks',
				'status'              => $auto_rolled_back ? 'auto_rolled_back' : 'applied',
				'auto_rolled_back'    => $auto_rolled_back,
				'smoke_probe_state'   => $probe_state,
				'log_id'              => $log_id,
				'verification'        => $exec['verification'] ?? [],
				'tweaks'              => Perf_Runtime_Tweaks::get_tweaks(),
				'preflight_conflicts' => Perf_Runtime_Tweaks::check_preflight_conflicts( $proposed ),
			];
		}

		return new WP_Error(
			'mcp_invalid_action',
			'Invalid action. Use get_tweaks, preview_tweaks, apply_tweaks, activate_kill_switch, deactivate_kill_switch, cloudflare_status, or cloudflare_purge.'
		);
	}
}
