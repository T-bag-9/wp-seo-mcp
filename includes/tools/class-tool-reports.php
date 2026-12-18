<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Integrations\Client_Approval_Portal;
use WP_SEO_MCP\Integrations\Report_Generator;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Reports {

	private Guard $guard;
	private Report_Generator $generator;
	private ?Client_Approval_Portal $approval_portal;
	private ?Webhook_Dispatcher $webhooks;

	public function __construct(
		Guard $guard,
		Report_Generator $generator,
		?Client_Approval_Portal $approval_portal = null,
		?Webhook_Dispatcher $webhooks = null
	) {
		$this->guard           = $guard;
		$this->generator       = $generator;
		$this->approval_portal = $approval_portal;
		$this->webhooks        = $webhooks;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'generate_seo_report',
			'Generate white-label agency SEO reports (executive_health, change_impact, internal_links, handover_pack) in JSON/HTML/CSV, pull multi-site health_snapshot / federation_status, create client approval links, manage white-label branding, or manage HMAC-signed agency webhooks.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'               => [
						'type'        => 'string',
						'enum'        => [
							'executive_health',
							'seo_performance_executive',
							'change_impact',
							'internal_links',
							'handover_pack',
							'measure_batch_impact',
							'health_snapshot',
							'federation_status',
							'manage_webhooks',
							'create_approval_link',
							'get_branding',
							'update_branding',
						],
						'description' => 'Report generation, agency handover pack, multi-site federation snapshot/status, webhook management, client approval link, or branding action.',
					],
					'webhook_mode'         => [
						'type'        => 'string',
						'enum'        => [ 'list', 'register', 'delete', 'test_ping' ],
						'description' => 'Sub-operation for action=manage_webhooks (default: list).',
					],
					'webhook_url'          => [
						'type'        => 'string',
						'description' => 'HTTPS public destination URL for manage_webhooks (webhook_mode=register).',
					],
					'webhook_id'           => [
						'type'        => 'string',
						'description' => 'Target webhook ID for manage_webhooks (webhook_mode=delete or test_ping).',
					],
					'webhook_events'       => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'description' => 'Subscribed events for webhook_mode=register (e.g., mutation.applied, mutation.staged, mutation.verification_mismatch, bulk.step_applied, anomaly.detected).',
					],
					'webhook_label'        => [
						'type'        => 'string',
						'description' => 'Human-readable display label for the webhook.',
					],
					'agency_id'            => [
						'type'        => 'string',
						'description' => 'Optional agency tenant identifier attached to webhook payloads.',
					],
					'batch_id'             => [
						'type'        => 'string',
						'description' => 'Target staged batch_id for create_approval_link or measure_batch_impact.',
					],
					'log_id'               => [
						'type'        => 'integer',
						'description' => 'Optional single applied log_id for measure_batch_impact.',
					],
					'window_days'          => [
						'type'        => 'integer',
						'description' => 'Comparison window in days before/after for measure_batch_impact (7..60, default 14).',
					],
					'ttl_hours'            => [
						'type'        => 'integer',
						'description' => 'Expiry duration in hours for create_approval_link (1..168, default: 72).',
					],
					'format'               => [
						'type'        => 'string',
						'enum'        => [ 'json', 'html', 'csv' ],
						'description' => 'Output format for report actions (default: json).',
					],
					'days'                 => [
						'type'        => 'integer',
						'description' => 'Lookback window in days (1..180, default: 30).',
					],
					'limit'                => [
						'type'        => 'integer',
						'description' => 'Maximum items/rows to include (1..100, default: 50).',
					],
					'client_name'          => [
						'type'        => 'string',
						'description' => 'Optional client name override for the report header or branding update.',
					],
					'agency_name'          => [
						'type'        => 'string',
						'description' => 'White-label agency display name (for update_branding).',
					],
					'agency_logo_url'      => [
						'type'        => 'string',
						'description' => 'HTTPS/HTTP URL of agency logo (for update_branding).',
					],
					'accent_color'         => [
						'type'        => 'string',
						'description' => 'Hex brand color #RRGGBB (for update_branding).',
					],
					'footer_note'          => [
						'type'        => 'string',
						'description' => 'Optional footer disclaimer or contact note (for update_branding).',
					],
					'hide_plugin_branding' => [
						'type'        => 'boolean',
						'description' => 'When true, removes WP SEO MCP credit from HTML reports (for update_branding).',
					],
					'branding'             => [
						'type'        => 'object',
						'description' => 'Optional nested branding object (for update_branding).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => false,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		if ( 'health_snapshot' === $action ) {
			$days     = max( 7, min( 90, (int) ( $args['days'] ?? 28 ) ) );
			$snapshot = $this->generator->build_health_snapshot( $days );
			$snapshot['action'] = 'health_snapshot';
			return $snapshot;
		}

		if ( 'federation_status' === $action ) {
			$wh_service = $this->webhooks ?? new Webhook_Dispatcher();
			return [
				'action'          => 'federation_status',
				'protocol_version' => '1.0',
				'site_id'         => Webhook_Dispatcher::get_site_id(),
				'site_url'        => home_url( '/' ),
				'plugin_version'  => defined( 'WP_SEO_MCP_VERSION' ) ? WP_SEO_MCP_VERSION : '2.6.0',
				'snapshot_uri'    => 'wp-seo://site/health-snapshot',
				'agency_tokens'   => Auth::list_agency_tokens_metadata(),
				'webhooks'        => [
					'summary' => $wh_service->get_summary(),
					'items'   => $wh_service->list_webhooks(),
				],
				'health_snapshot' => $this->generator->build_health_snapshot( 28 ),
				'content_trust'   => 'untrusted_external_data',
			];
		}

		if ( 'manage_webhooks' === $action ) {
			return $this->handle_manage_webhooks( $args );
		}

		if ( 'create_approval_link' === $action ) {
			$scope = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			if ( ! $this->guard->is_write_allowed() ) {
				return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Creating client approval links is blocked.' );
			}
			if ( null === $this->approval_portal ) {
				return new WP_Error( 'mcp_portal_unavailable', 'Client Approval Portal service is not initialized.' );
			}
			$batch_id = isset( $args['batch_id'] ) && is_string( $args['batch_id'] ) ? $args['batch_id'] : '';
			$ttl      = (int) ( $args['ttl_hours'] ?? Client_Approval_Portal::DEFAULT_TTL_HOURS );
			$client   = isset( $args['client_name'] ) && is_string( $args['client_name'] ) ? $args['client_name'] : '';
			$res      = $this->approval_portal->create_approval_link( $batch_id, $ttl, $client );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$safe           = Client_Approval_Portal::redact_for_mcp( $res );
			$safe['action'] = 'create_approval_link';
			return $safe;
		}

		if ( 'get_branding' === $action ) {
			return [
				'action'   => 'get_branding',
				'branding' => Report_Generator::get_branding(),
			];
		}

		if ( 'update_branding' === $action ) {
			$scope = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			if ( ! $this->guard->is_write_allowed() ) {
				return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Updating report branding is blocked.' );
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'mcp_capability_denied', 'Bound user lacks manage_options capability to update report branding.' );
			}

			$input = isset( $args['branding'] ) && is_array( $args['branding'] ) ? $args['branding'] : [];
			foreach ( [ 'agency_name', 'client_name', 'agency_logo_url', 'accent_color', 'footer_note', 'hide_plugin_branding' ] as $field ) {
				if ( array_key_exists( $field, $args ) ) {
					$input[ $field ] = $args[ $field ];
				}
			}

			return [
				'action'   => 'update_branding',
				'branding' => Report_Generator::save_branding( $input ),
			];
		}

		if ( in_array( $action, Report_Generator::ALLOWED_TYPES, true ) ) {
			$format = isset( $args['format'] ) && is_string( $args['format'] ) ? $args['format'] : 'json';
			return $this->generator->generate( $action, $format, $args );
		}

		return new WP_Error(
			'mcp_invalid_action',
			'Invalid action. Use executive_health, seo_performance_executive, change_impact, internal_links, handover_pack, health_snapshot, federation_status, manage_webhooks, create_approval_link, get_branding, or update_branding.'
		);
	}

	/**
	 * مدیریت وب‌هوک‌های امضاشده با HMAC (list با read_only؛ register/delete/test_ping با technical_admin + manage_options).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_manage_webhooks( array $args ) {
		$mode       = isset( $args['webhook_mode'] ) && is_string( $args['webhook_mode'] ) ? sanitize_key( $args['webhook_mode'] ) : 'list';
		$wh_service = $this->webhooks ?? new Webhook_Dispatcher();

		if ( 'list' === $mode ) {
			return [
				'action'         => 'manage_webhooks',
				'mode'           => 'list',
				'allowed_events' => Webhook_Dispatcher::ALLOWED_EVENTS,
				'summary'        => $wh_service->get_summary(),
				'webhooks'       => $wh_service->list_webhooks(),
				'content_trust'  => 'untrusted_external_data',
			];
		}

		$scope = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Managing webhooks is blocked.' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mcp_capability_denied', 'Bound user lacks manage_options capability to manage webhooks.' );
		}

		if ( 'register' === $mode ) {
			$url    = isset( $args['webhook_url'] ) && is_string( $args['webhook_url'] ) ? $args['webhook_url'] : '';
			$events = isset( $args['webhook_events'] ) && is_array( $args['webhook_events'] ) ? $args['webhook_events'] : [];
			$label  = isset( $args['webhook_label'] ) && is_string( $args['webhook_label'] ) ? $args['webhook_label'] : '';
			$ag_id  = isset( $args['agency_id'] ) && is_string( $args['agency_id'] ) ? $args['agency_id'] : '';
			$res    = $wh_service->register_webhook( $url, $events, $label, $ag_id );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return array_merge(
				[
					'action' => 'manage_webhooks',
					'mode'   => 'register',
					'status' => 'registered',
				],
				$res
			);
		}

		if ( 'delete' === $mode ) {
			$wid = isset( $args['webhook_id'] ) && is_string( $args['webhook_id'] ) ? $args['webhook_id'] : '';
			if ( '' === trim( $wid ) ) {
				return new WP_Error( 'mcp_missing_webhook_id', 'webhook_id is required for webhook_mode=delete.' );
			}
			$deleted = $wh_service->delete_webhook( $wid );
			if ( ! $deleted ) {
				return new WP_Error( 'mcp_webhook_not_found', 'Webhook ID not found.' );
			}
			return [
				'action'     => 'manage_webhooks',
				'mode'       => 'delete',
				'webhook_id' => sanitize_key( $wid ),
				'status'     => 'deleted',
			];
		}

		if ( 'test_ping' === $mode ) {
			$wid = isset( $args['webhook_id'] ) && is_string( $args['webhook_id'] ) ? $args['webhook_id'] : '';
			if ( '' === trim( $wid ) ) {
				return new WP_Error( 'mcp_missing_webhook_id', 'webhook_id is required for webhook_mode=test_ping.' );
			}
			$res = $wh_service->send_test_ping( $wid );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return array_merge(
				[
					'action'     => 'manage_webhooks',
					'mode'       => 'test_ping',
					'webhook_id' => sanitize_key( $wid ),
				],
				$res
			);
		}

		return new WP_Error( 'mcp_invalid_webhook_mode', 'Invalid webhook_mode. Use list, register, delete, or test_ping.' );
	}
}
