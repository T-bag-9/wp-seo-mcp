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

	private const REST_NAMESPACE = 'seo-mcp/v1';
	private const ROUTE          = '/mcp';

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
		if ( 0 !== strpos( $route, '/' . self::REST_NAMESPACE . '/' ) ) {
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

		$session_id = trim( (string) $request->get_header( 'mcp-session-id' ) );
		if ( '' !== $session_id ) {
			$headers['Mcp-Session-Id'] = $session_id;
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

		if ( '' === $session_id && is_array( $payload ) && ( $payload['method'] ?? '' ) === 'initialize' ) {
			$headers['Mcp-Session-Id'] = 'wsmcp_sess_' . bin2hex( random_bytes( 12 ) );
		}

		$response_data = $this->handler->handle( $payload, '' !== $protocol_version ? $protocol_version : null );

		if ( is_array( $response_data ) && is_array( $response_data['result'] ?? null ) && ! empty( $response_data['result']['protocolVersion'] ) && is_string( $response_data['result']['protocolVersion'] ) ) {
			$headers['MCP-Protocol-Version'] = $response_data['result']['protocolVersion'];
		}

		if ( null === $response_data ) {
			return new WP_REST_Response( null, 202, $this->get_cors_headers() );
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
		$session_id = trim( (string) $request->get_header( 'mcp-session-id' ) );
		if ( '' !== $session_id ) {
			$extra['Mcp-Session-Id'] = $session_id;
		}

		return new WP_REST_Response( null, 204, $this->get_cors_headers( $extra ) );
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	private function get_cors_headers( array $extra = [] ): array {
		return Auth::build_cors_headers( $extra );
	}
}
