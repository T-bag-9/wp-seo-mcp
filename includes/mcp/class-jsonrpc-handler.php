<?php
declare(strict_types=1);

namespace WP_SEO_MCP\MCP;

use Throwable;
use WP_SEO_MCP\Security\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JsonRpc_Handler {

	private const SUPPORTED_PROTOCOL_VERSIONS = [
		'2025-11-25',
		'2025-06-18',
		'2025-03-26',
		'2024-11-05',
	];

	private const LEGACY_BATCH_PROTOCOL_VERSIONS = [
		'2025-03-26',
		'2024-11-05',
	];

	private Tool_Registry $registry;

	private ?Auth $auth;

	private ?MCP_Resources $resources;

	private bool $client_supports_elicitation = false;

	private bool $client_supports_ui = false;

	/** @var array<string, mixed>|null */
	private ?array $active_session = null;

	public function __construct( Tool_Registry $registry, ?Auth $auth = null, ?MCP_Resources $resources = null ) {
		$this->registry  = $registry;
		$this->auth      = $auth;
		$this->resources = $resources;
	}

	/**
	 * Configure session context for the current request (hybrid Stateful + Stateless support).
	 *
	 * @param array<string, mixed>|null $session_state
	 */
	public function set_session_context( string $session_id, ?array $session_state ): void {
		$clean_id = trim( $session_id );
		if ( '' === $clean_id || ! is_array( $session_state ) ) {
			$this->active_session              = null;
			$this->client_supports_elicitation = false;
			$this->client_supports_ui          = false;
			return;
		}

		$this->active_session              = $session_state;
		$this->client_supports_elicitation = ! empty( $session_state['supports_elicitation'] );
		$this->client_supports_ui          = ! empty( $session_state['supports_ui'] );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_active_session(): ?array {
		return $this->active_session;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_negotiated_capabilities_snapshot(): array {
		return [
			'supports_elicitation' => $this->client_supports_elicitation,
			'supports_ui'          => $this->client_supports_ui,
		];
	}

	/**
	 * @return string[]
	 */
	public static function get_supported_protocol_versions(): array {
		return self::SUPPORTED_PROTOCOL_VERSIONS;
	}

	/**
	 * JSON-RPC protocol-level batching was removed in MCP 2025-06-18.
	 * Allowed only for legacy protocol versions (2024-11-05, 2025-03-26) or when header is omitted.
	 */
	public static function is_batch_allowed_for_version( ?string $protocol_version ): bool {
		if ( null === $protocol_version ) {
			return true;
		}
		$ver = trim( $protocol_version );
		if ( '' === $ver ) {
			return true;
		}
		return in_array( $ver, self::LEGACY_BATCH_PROTOCOL_VERSIONS, true );
	}

	/**
	 * @param mixed       $payload
	 * @param string|null $protocol_version Optional MCP-Protocol-Version HTTP header value.
	 * @return array|null
	 */
	public function handle( $payload, ?string $protocol_version = null ): ?array {
		if ( ! is_array( $payload ) ) {
			return $this->error_response( null, -32700, 'Parse error: invalid JSON payload.' );
		}

		if ( $this->is_list_array( $payload ) ) {
			if ( ! self::is_batch_allowed_for_version( $protocol_version ) ) {
				return $this->error_response(
					null,
					-32600,
					sprintf(
						'Invalid Request: JSON-RPC batching was removed in MCP %s. Send single JSON-RPC objects or use manage_bulk_operations for bulk SEO jobs.',
						trim( (string) $protocol_version )
					)
				);
			}
			if ( empty( $payload ) || count( $payload ) > 10 ) {
				return $this->error_response( null, -32600, 'Invalid Request: batch must contain 1 to 10 requests.' );
			}

			if ( count( $payload ) > 1 && null !== $this->auth ) {
				$rl = $this->auth->consume_rate_limit_units( count( $payload ) - 1 );
				if ( is_wp_error( $rl ) ) {
					return $this->error_response( null, -32029, $rl->get_error_message() );
				}
			}

			$responses = [];
			foreach ( $payload as $item ) {
				if ( ! is_array( $item ) || $this->is_list_array( $item ) ) {
					$responses[] = $this->error_response( null, -32600, 'Invalid Request: batch item must be a JSON-RPC object.' );
					continue;
				}
				$single = $this->handle_single( $item );
				if ( null !== $single ) {
					$responses[] = $single;
				}
			}

			return empty( $responses ) ? null : $responses;
		}

		return $this->handle_single( $payload );
	}

	private function handle_single( array $payload ): ?array {
		$is_notification = ! array_key_exists( 'id', $payload );
		$id              = $is_notification ? null : $payload['id'];

		if ( ! $is_notification && null !== $id && ! is_string( $id ) && ! is_int( $id ) && ! is_float( $id ) ) {
			return $this->error_response( null, -32600, 'Invalid Request: id must be a string, number, or null.' );
		}

		if ( ( $payload['jsonrpc'] ?? null ) !== '2.0' || empty( $payload['method'] ) || ! is_string( $payload['method'] ) ) {
			return $this->error_response( $id, -32600, 'Invalid Request: missing jsonrpc 2.0 or method.' );
		}

		if ( array_key_exists( 'params', $payload ) && null !== $payload['params'] && ! is_array( $payload['params'] ) ) {
			return $this->error_response( $id, -32602, 'Invalid params: params must be an object or array.' );
		}

		$method = $payload['method'];
		$params = isset( $payload['params'] ) && is_array( $payload['params'] ) ? $payload['params'] : [];

		if ( $is_notification ) {
			return null;
		}

		switch ( $method ) {
			case 'initialize':
				return $this->handle_initialize( $id, $params );

			case 'ping':
				return $this->result_response( $id, (object) [] );

			case 'tools/list':
				$err = $this->check_read_scope( $id );
				if ( null !== $err ) {
					return $err;
				}
				$filter_by_scope = ! empty( $params['filter_by_scope'] );
				$tools_defs      = ( $filter_by_scope && null !== $this->auth && $this->auth->has_authenticated_client() )
					? $this->registry->get_definitions_for_scopes( $this->auth->get_current_scopes() )
					: $this->registry->get_definitions();
				if ( null !== $this->auth && $this->auth->has_authenticated_client() ) {
					$tools_defs = array_values(
						array_filter(
							$tools_defs,
							fn( array $def ): bool => $this->auth->is_tool_permitted_for_current_token( (string) ( $def['name'] ?? '' ) )
						)
					);
				}
				return $this->result_response(
					$id,
					[ 'tools' => $tools_defs ]
				);

			case 'tools/call':
				return $this->handle_tool_call( $id, $params );

			case 'resources/list':
				return $this->handle_resources_list( $id );

			case 'resources/read':
				return $this->handle_resources_read( $id, $params );

			case 'prompts/list':
				return $this->handle_prompts_list( $id );

			case 'prompts/get':
				return $this->handle_prompts_get( $id, $params );

			default:
				return $this->error_response(
					$id,
					-32601,
					sprintf( 'Method not found: %s', $method )
				);
		}
	}

	private function handle_initialize( $id, array $params ): array {
		$client_version = isset( $params['protocolVersion'] ) && is_string( $params['protocolVersion'] )
			? $params['protocolVersion']
			: self::SUPPORTED_PROTOCOL_VERSIONS[1];

		$negotiated = in_array( $client_version, self::SUPPORTED_PROTOCOL_VERSIONS, true )
			? $client_version
			: self::SUPPORTED_PROTOCOL_VERSIONS[1];

		$client_caps                       = isset( $params['capabilities'] ) && is_array( $params['capabilities'] ) ? $params['capabilities'] : [];
		$this->client_supports_elicitation = ! empty( $client_caps['elicitation'] ) || ! empty( $client_caps['experimental']['elicitation'] );
		$this->client_supports_ui          = ! empty( $client_caps['ui'] ) || ! empty( $client_caps['experimental']['ui'] ) || ! empty( $client_caps['extensions']['ui'] );

		$capabilities = [
			'tools'        => [
				'listChanged' => false,
			],
			'experimental' => [
				'elicitation' => [
					'supported' => true,
					'modes'     => [ 'high_risk_confirmation' ],
				],
				'ui'          => [
					'supported'  => true,
					'card_types' => [ 'serp_preview', 'gsc_metrics', 'diff_preview' ],
				],
			],
		];

		if ( null !== $this->resources ) {
			$capabilities['resources'] = [
				'subscribe'   => false,
				'listChanged' => false,
			];
			$capabilities['prompts']   = [
				'listChanged' => false,
			];
		}

		return $this->result_response(
			$id,
			[
				'protocolVersion' => $negotiated,
				'capabilities'    => $capabilities,
				'serverInfo'      => [
					'name'    => 'wp-seo-mcp',
					'version' => WP_SEO_MCP_VERSION,
				],
			]
		);
	}

	private function check_read_scope( $id ): ?array {
		if ( null !== $this->auth && $this->auth->has_authenticated_client() ) {
			if ( ! $this->auth->current_token_has_scope( 'read_only' ) ) {
				return $this->error_response(
					$id,
					-32003,
					'Forbidden: Token lacks required scope "read_only".'
				);
			}
		}
		return null;
	}

	private function handle_resources_list( $id ): array {
		if ( null === $this->resources ) {
			return $this->error_response( $id, -32601, 'Method not found: resources/list' );
		}
		$err = $this->check_read_scope( $id );
		if ( null !== $err ) {
			return $err;
		}
		return $this->result_response( $id, [ 'resources' => $this->resources->list_resources() ] );
	}

	private function handle_resources_read( $id, array $params ): array {
		if ( null === $this->resources ) {
			return $this->error_response( $id, -32601, 'Method not found: resources/read' );
		}
		$err = $this->check_read_scope( $id );
		if ( null !== $err ) {
			return $err;
		}
		$uri = isset( $params['uri'] ) && is_string( $params['uri'] ) ? $params['uri'] : '';
		$res = $this->resources->read_resource( $uri );
		if ( is_wp_error( $res ) ) {
			return $this->error_response( $id, -32602, $res->get_error_message() );
		}
		return $this->result_response( $id, $res );
	}

	private function handle_prompts_list( $id ): array {
		if ( null === $this->resources ) {
			return $this->error_response( $id, -32601, 'Method not found: prompts/list' );
		}
		$err = $this->check_read_scope( $id );
		if ( null !== $err ) {
			return $err;
		}
		return $this->result_response( $id, [ 'prompts' => $this->resources->list_prompts() ] );
	}

	private function handle_prompts_get( $id, array $params ): array {
		if ( null === $this->resources ) {
			return $this->error_response( $id, -32601, 'Method not found: prompts/get' );
		}
		$err = $this->check_read_scope( $id );
		if ( null !== $err ) {
			return $err;
		}
		$name      = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : [];
		$res       = $this->resources->get_prompt( $name, $arguments );
		if ( is_wp_error( $res ) ) {
			return $this->error_response( $id, -32602, $res->get_error_message() );
		}
		return $this->result_response( $id, $res );
	}

	private function is_list_array( array $arr ): bool {
		return [] === $arr || array_keys( $arr ) === range( 0, count( $arr ) - 1 );
	}

	private function handle_tool_call( $id, array $params ): array {
		if ( ! isset( $params['name'] ) || ! is_string( $params['name'] ) || '' === trim( $params['name'] ) ) {
			return $this->error_response(
				$id,
				-32602,
				'Invalid params: tool name is required.'
			);
		}
		if ( array_key_exists( 'arguments', $params ) && null !== $params['arguments'] && ! is_array( $params['arguments'] ) ) {
			return $this->error_response(
				$id,
				-32602,
				'Invalid params: arguments must be an object.'
			);
		}

		$tool_name = $params['name'];
		$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : [];

		$include_ui            = $this->client_supports_ui || ! empty( $arguments['_include_ui'] );
		$elicitation_confirmed = ! empty( $arguments['_elicitation_confirmed'] );
		unset( $arguments['_include_ui'], $arguments['_elicitation_confirmed'] );

		if ( $this->client_supports_elicitation && ! $elicitation_confirmed ) {
			$elicitation = $this->build_high_risk_elicitation( $tool_name, $arguments );
			if ( null !== $elicitation ) {
				return $this->result_response(
					$id,
					[
						'content' => [
							[
								'type' => 'text',
								'text' => (string) wp_json_encode( $elicitation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
							],
						],
						'isError' => false,
						'_meta'   => [
							'elicitation' => $elicitation,
						],
					]
				);
			}
		}

		if ( ! $this->registry->has( $tool_name ) ) {
			return $this->error_response(
				$id,
				-32602,
				sprintf( 'Unknown tool: %s', $tool_name )
			);
		}

		if ( null !== $this->auth && $this->auth->has_authenticated_client() ) {
			if ( ! $this->auth->is_tool_permitted_for_current_token( $tool_name ) ) {
				return $this->error_response(
					$id,
					-32003,
					sprintf( 'Forbidden: Agency token policy does not permit tool "%s".', $tool_name )
				);
			}
			$required_scope = $this->registry->get_required_scope( $tool_name );
			if ( ! $this->auth->current_token_has_scope( $required_scope ) ) {
				return $this->error_response(
					$id,
					-32003,
					sprintf( 'Forbidden: Token lacks required scope "%s" for tool "%s".', $required_scope, $tool_name )
				);
			}
		}

		try {
			$result = $this->registry->execute( $tool_name, $arguments );

			if ( is_wp_error( $result ) ) {
				if ( 'mcp_insufficient_scope' === $result->get_error_code() ) {
					return $this->error_response(
						$id,
						-32003,
						$result->get_error_message()
					);
				}

				return $this->tool_result_response(
					$id,
					[
						'error'   => $result->get_error_code(),
						'message' => $result->get_error_message(),
					],
					true
				);
			}

			return $this->tool_result_response( $id, $result, false, $include_ui ? $tool_name : '' );
		} catch ( Throwable $e ) {
			return $this->tool_result_response(
				$id,
				[
					'error'   => 'tool_execution_exception',
					'message' => $e->getMessage(),
				],
				true
			);
		}
	}

	private function tool_result_response( $id, $data, bool $is_error, string $ui_tool_name = '' ): array {
		$text = is_string( $data )
			? $data
			: wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$payload = [
			'content' => [
				[
					'type' => 'text',
					'text' => (string) $text,
				],
			],
			'isError' => $is_error,
		];

		if ( ! $is_error && '' !== $ui_tool_name && is_array( $data ) ) {
			$ui_card = $this->build_mcp_ui_card( $ui_tool_name, $data );
			if ( null !== $ui_card ) {
				$payload['_meta'] = [ 'ui' => $ui_card ];
			}
		}

		return $this->result_response( $id, $payload );
	}

	/**
	 * تولید درخواست تاییدیه تعاملی (MCP Elicitation) برای عملیات پرریسک در کلاینت‌های پشتیبانی‌کننده.
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_high_risk_elicitation( string $tool_name, array $arguments ): ?array {
		$action = isset( $arguments['action'] ) && is_string( $arguments['action'] ) ? sanitize_key( $arguments['action'] ) : '';
		$reason = '';

		if ( 'manage_seo_controls' === $tool_name && 'set_robots' === $action ) {
			$dirs = isset( $arguments['directives'] ) && is_array( $arguments['directives'] ) ? $arguments['directives'] : [];
			if ( in_array( 'noindex', $dirs, true ) ) {
				$reason = 'Applying noindex removes this page from Google search results.';
			}
		} elseif ( 'manage_404_and_redirects' === $tool_name && 'propose_redirect' === $action && ! empty( $arguments['allow_live_source'] ) ) {
			$reason = 'Redirecting an active 200 OK live URL can cause immediate traffic loss.';
		} elseif ( 'manage_bulk_operations' === $tool_name && 'rollback_batch' === $action && ! empty( $arguments['force'] ) ) {
			$reason = 'Force rollback will overwrite manual edits made after the batch ran.';
		}

		if ( '' === $reason ) {
			return null;
		}

		return [
			'status'          => 'elicitation_required',
			'method'          => 'elicitation/create',
			'tool'            => $tool_name,
			'action'          => $action,
			'message'         => $reason . ' Please confirm to proceed.',
			'requestedSchema' => [
				'type'       => 'object',
				'required'   => [ 'confirm' ],
				'properties' => [
					'confirm' => [
						'type'        => 'boolean',
						'title'       => 'Confirm high-risk SEO change',
						'description' => 'Re-call the tool with _elicitation_confirmed=true after user confirmation.',
					],
				],
			],
		];
	}

	/**
	 * ساخت کارت گرافیکی استاندارد MCP Apps UI (SERP / GSC / Diff) برای کلاینت‌های پشتیبانی‌کننده.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|null
	 */
	private function build_mcp_ui_card( string $tool_name, array $data ): ?array {
		if ( in_array( $tool_name, [ 'diagnose_page', 'audit_posts_seo' ], true ) ) {
			$meta = isset( $data['meta'] ) && is_array( $data['meta'] ) ? $data['meta'] : $data;
			return [
				'type'  => 'serp_preview',
				'title' => (string) ( $meta['seo_title'] ?? $meta['title'] ?? '' ),
				'url'   => (string) ( $data['url'] ?? '' ),
				'desc'  => (string) ( $meta['meta_description'] ?? $meta['description'] ?? '' ),
			];
		}

		if ( in_array( $tool_name, [ 'update_seo_metadata', 'edit_elementor_text', 'edit_gutenberg_blocks', 'edit_classic_html_text', 'edit_post_core_text', 'edit_site_and_meta_text', 'compile_optimization_bundle' ], true ) ) {
			return [
				'type'   => 'diff_preview',
				'status' => (string) ( $data['status'] ?? '' ),
				'post_id' => (int) ( $data['post_id'] ?? 0 ),
				'changes' => $data['changes'] ?? $data['updated_fields'] ?? [],
			];
		}

		if ( in_array( $tool_name, [ 'analyze_gsc_opportunities', 'get_search_console_data' ], true ) ) {
			return [
				'type'   => 'gsc_metrics',
				'action' => (string) ( $data['action'] ?? $data['report_type'] ?? '' ),
				'count'  => (int) ( $data['alerts_count'] ?? $data['count'] ?? count( (array) ( $data['rows'] ?? [] ) ) ),
			];
		}

		return null;
	}

	private function result_response( $id, $result ): array {
		return [
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		];
	}

	private function error_response( $id, int $code, string $message ): array {
		return [
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => [
				'code'    => $code,
				'message' => $message,
			],
		];
	}
}
