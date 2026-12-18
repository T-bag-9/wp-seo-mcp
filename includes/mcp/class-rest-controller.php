<?php
declare(strict_types=1);

namespace WP_SEO_MCP\MCP;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_SEO_MCP\Security\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rest_Controller {

	private const REST_NAMESPACE      = 'seo-mcp/v1';
	private const ROUTE               = '/mcp';
	private const SESSION_TTL_SECONDS = 3600;
	private const SESSION_PREFIX      = 'wp_seo_mcp_sess_';

	private Auth $auth;
	private JsonRpc_Handler $handler;

	public function __construct( Auth $auth, JsonRpc_Handler $handler ) {
		$this->auth    = $auth;
		$this->handler = $handler;
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'handle_post' ],
					'permission_callback' => [ $this->auth, 'check_permission' ],
				],
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'handle_get' ],
					'permission_callback' => [ $this->auth, 'check_permission' ],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'handle_delete' ],
					'permission_callback' => [ $this->auth, 'check_permission' ],
				],
				[
					'methods'             => 'OPTIONS',
					'callback'            => [ $this, 'handle_options' ],
					'permission_callback' => '__return_true',
				],
			]
		);

		add_filter( 'rest_allowed_cors_headers', [ $this, 'filter_allowed_cors_headers' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'filter_rest_post_dispatch' ], 10, 3 );
	}

	/**
	 * @param string[] $allow_headers
	 * @return string[]
	 */
	public function filter_allowed_cors_headers( array $allow_headers ): array {
		foreach ( [ 'Authorization', 'Content-Type', 'Mcp-Session-Id', 'MCP-Protocol-Version', 'X-SEO-MCP-Key' ] as $header ) {
			if ( ! in_array( $header, $allow_headers, true ) ) {
				$allow_headers[] = $header;
			}
		}
		return $allow_headers;
	}

	/**
	 * @param \WP_HTTP_Response $result
	 * @param WP_REST_Server    $server
	 * @param WP_REST_Request   $request
	 * @return \WP_HTTP_Response
	 */
	public function filter_rest_post_dispatch( $result, $server, $request ) {
		$route = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		$cors_routes = [
			'/' . self::REST_NAMESPACE . self::ROUTE,
			'/' . self::REST_NAMESPACE . '/oauth/token',
			'/' . self::REST_NAMESPACE . '/oauth/register',
			'/' . self::REST_NAMESPACE . '/oauth/.well-known/oauth-authorization-server',
		];
		if ( ! in_array( $route, $cors_routes, true ) ) {
			return $result;
		}

		foreach ( $this->get_cors_headers() as $name => $value ) {
			$result->header( $name, $value );
		}

		if ( '/' . self::REST_NAMESPACE . self::ROUTE === $route && 401 === $result->get_status() ) {
			$resource_metadata = rtrim( home_url(), '/' ) . '/.well-known/oauth-protected-resource/wp-json/' . self::REST_NAMESPACE . self::ROUTE;
			$result->header(
				'WWW-Authenticate',
				sprintf( 'Bearer resource_metadata="%s"', $resource_metadata )
			);
		}

		return $result;
	}

	public function handle_options(): WP_REST_Response {
		return new WP_REST_Response( null, 204, $this->get_cors_headers() );
	}

	public function handle_post( WP_REST_Request $request ): WP_REST_Response {
		$raw_body = $request->get_body();
		$payload  = json_decode( $raw_body, true );
		$headers  = $this->get_cors_headers(
			[
				'Content-Type' => 'application/json; charset=utf-8',
			]
		);

		$session_id = $this->sanitize_session_id( (string) $request->get_header( 'mcp-session-id' ) );
		$loaded_sid = '';
		if ( '' !== $session_id ) {
			$stored_sess = $this->load_session( $session_id );
			if ( is_array( $stored_sess ) && $this->session_matches_actor( $stored_sess ) ) {
				$this->handler->set_session_context( $session_id, $stored_sess );
				$headers['Mcp-Session-Id'] = $session_id;
				$loaded_sid                = $session_id;
			} else {
				// Stateless / non-bound Mcp-Session-Id: echo header for backward compatibility without loading foreign state.
				$this->handler->set_session_context( '', null );
				$headers['Mcp-Session-Id'] = $session_id;
			}
		} else {
			$this->handler->set_session_context( '', null );
		}

		$protocol_version = trim( (string) $request->get_header( 'mcp-protocol-version' ) );
		if ( '' !== $protocol_version && in_array( $protocol_version, JsonRpc_Handler::get_supported_protocol_versions(), true ) ) {
			$headers['MCP-Protocol-Version'] = $protocol_version;
		}

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_REST_Response(
				[
					'jsonrpc' => '2.0',
					'id'      => null,
					'error'   => [
						'code'    => -32700,
						'message' => 'Parse error: malformed JSON.',
					],
				],
				400,
				$headers
			);
		}

		$is_init_call = is_array( $payload ) && ( $payload['method'] ?? '' ) === 'initialize';
		if ( $is_init_call && '' === $loaded_sid ) {
			$new_sid                   = '' !== $session_id ? $session_id : ( 'wsmcp_sess_' . bin2hex( random_bytes( 12 ) ) );
			$headers['Mcp-Session-Id'] = $new_sid;
			$loaded_sid                = $new_sid;
		}

		$response_data = $this->handler->handle( $payload, '' !== $protocol_version ? $protocol_version : null );

		if ( is_array( $response_data ) && is_array( $response_data['result'] ?? null ) && ! empty( $response_data['result']['protocolVersion'] ) && is_string( $response_data['result']['protocolVersion'] ) ) {
			$headers['MCP-Protocol-Version'] = $response_data['result']['protocolVersion'];
		}

		if ( $is_init_call && '' !== $loaded_sid && is_array( $response_data ) && is_array( $response_data['result'] ?? null ) ) {
			$caps = $this->handler->get_negotiated_capabilities_snapshot();
			$this->save_session(
				$loaded_sid,
				[
					'protocol_version'     => (string) $response_data['result']['protocolVersion'],
					'supports_elicitation' => ! empty( $caps['supports_elicitation'] ),
					'supports_ui'          => ! empty( $caps['supports_ui'] ),
					'actor_key'            => $this->current_actor_key(),
					'created_at'           => time(),
				]
			);
		}

		if ( null === $response_data ) {
			return new WP_REST_Response( null, 202, $headers );
		}

		return new WP_REST_Response(
			$response_data,
			200,
			$headers
		);
	}

	public function handle_get(): WP_REST_Response {
		return new WP_REST_Response(
			[
				'message' => 'This MCP server uses Streamable HTTP over POST.',
			],
			405,
			$this->get_cors_headers(
				[
					'Allow'        => 'POST, DELETE, OPTIONS',
					'Content-Type' => 'application/json; charset=utf-8',
				]
			)
		);
	}

	public function handle_delete( WP_REST_Request $request ): WP_REST_Response {
		$extra      = [];
		$session_id = $this->sanitize_session_id( (string) $request->get_header( 'mcp-session-id' ) );
		if ( '' !== $session_id ) {
			$stored = $this->load_session( $session_id );
			if ( is_array( $stored ) && $this->session_matches_actor( $stored ) ) {
				$this->delete_session( $session_id );
			}
			$this->handler->set_session_context( '', null );
			$extra['Mcp-Session-Id'] = $session_id;
		}

		return new WP_REST_Response( null, 204, $this->get_cors_headers( $extra ) );
	}

	private function sanitize_session_id( string $raw ): string {
		$trimmed = trim( $raw );
		if ( '' === $trimmed || strlen( $trimmed ) > 128 ) {
			return '';
		}
		return 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $trimmed ) ? $trimmed : '';
	}

	private function current_actor_key(): string {
		if ( $this->auth->has_authenticated_client() ) {
			return 'client:' . $this->auth->get_current_client_id() . '|user:' . (string) get_current_user_id();
		}
		return 'anon_user:' . (string) get_current_user_id();
	}

	/**
	 * @param array<string, mixed> $stored
	 */
	private function session_matches_actor( array $stored ): bool {
		$expected = (string) ( $stored['actor_key'] ?? '' );
		return '' !== $expected && hash_equals( $expected, $this->current_actor_key() );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function load_session( string $session_id ): ?array {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$data = get_transient( self::SESSION_PREFIX . hash( 'sha256', $session_id ) );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function save_session( string $session_id, array $payload ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::SESSION_PREFIX . hash( 'sha256', $session_id ), $payload, self::SESSION_TTL_SECONDS );
		}
	}

	private function delete_session( string $session_id ): void {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::SESSION_PREFIX . hash( 'sha256', $session_id ) );
		}
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	private function get_cors_headers( array $extra = [] ): array {
		return Auth::build_cors_headers( $extra );
	}
}
