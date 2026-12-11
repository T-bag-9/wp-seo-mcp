<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use function WP_SEO_MCP\get_settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Auth::class ) ) {
	require_once __DIR__ . '/class-auth.php';
}
if ( ! class_exists( Secret_Vault::class ) && file_exists( __DIR__ . '/class-secret-vault.php' ) ) {
	require_once __DIR__ . '/class-secret-vault.php';
}

class OAuth_Server {

	public const REST_NAMESPACE           = 'seo-mcp/v1';
	public const CLIENTS_OPTION_KEY       = 'wp_seo_mcp_oauth_clients';
	public const ACCESS_TOKENS_OPTION_KEY = 'wp_seo_mcp_oauth_tokens';
	public const REFRESH_TOKENS_OPTION_KEY = 'wp_seo_mcp_oauth_refresh_tokens';
	public const CODE_TRANSIENT_PREFIX     = 'wp_seo_mcp_oauth_code_';
	public const AUTH_REQ_TRANSIENT_PREFIX = 'wp_seo_mcp_oauth_req_';
	public const ACCESS_TOKEN_TTL          = 3600;
	public const REFRESH_TOKEN_TTL         = 2592000;
	public const REFRESH_GRACE_SECONDS     = 60;
	public const AUTH_CODE_TTL             = 300;
	public const AUTH_REQ_TTL              = 600;
	public const MAX_CLIENTS               = 100;
	public const DCR_RATE_LIMIT_MAX        = 10;
	public const DCR_RATE_LIMIT_WINDOW     = 900;
	public const DCR_RATE_OPTION_PREFIX    = '_wp_seo_mcp_dcr_rl_';
	public const LOCK_OPTION_PREFIX        = '_wp_seo_mcp_oa_lock_';
	public const LOCK_TTL_SECONDS          = 10;

	public function register_well_known_hooks(): void {
		add_action( 'init', [ $this, 'register_rewrite_rules' ] );
		add_filter( 'query_vars', [ $this, 'register_query_vars' ] );
		add_action( 'parse_request', [ $this, 'maybe_serve_well_known' ], 1 );
	}

	public function register_rewrite_rules(): void {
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

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function register_query_vars( array $vars ): array {
		$vars[] = 'wp_seo_mcp_well_known';
		return $vars;
	}

	/**
	 * @param \WP $wp
	 */
	public function maybe_serve_well_known( $wp ): void {
		$target = '';
		if ( is_object( $wp ) && isset( $wp->query_vars['wp_seo_mcp_well_known'] ) ) {
			$target = (string) $wp->query_vars['wp_seo_mcp_well_known'];
		}

		if ( '' === $target && ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$path = (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
			$path = rtrim( '/' . ltrim( $path, '/' ), '/' );
			if ( in_array( $path, [ '/.well-known/oauth-protected-resource/wp-json/seo-mcp/v1/mcp', '/.well-known/oauth-protected-resource' ], true ) ) {
				$target = 'oauth-protected-resource';
			} elseif ( in_array( $path, [ '/.well-known/oauth-authorization-server/wp-json/seo-mcp/v1/oauth', '/.well-known/oauth-authorization-server' ], true ) ) {
				$target = 'oauth-authorization-server';
			}
		}

		if ( '' === $target ) {
			return;
		}

		if ( 'OPTIONS' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			$this->send_json_and_exit( null, 204 );
		}

		if ( 'oauth-protected-resource' === $target ) {
			$this->send_json_and_exit( $this->get_protected_resource_metadata(), 200 );
		}

		if ( 'oauth-authorization-server' === $target ) {
			$this->send_json_and_exit( $this->get_authorization_server_metadata(), 200 );
		}
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/register',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'handle_register' ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => 'OPTIONS',
					'callback'            => [ $this, 'handle_options' ],
					'permission_callback' => '__return_true',
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/authorize',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'handle_authorize' ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'handle_authorize' ],
					'permission_callback' => '__return_true',
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/token',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'handle_token' ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => 'OPTIONS',
					'callback'            => [ $this, 'handle_options' ],
					'permission_callback' => '__return_true',
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/.well-known/oauth-authorization-server',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => function (): WP_REST_Response {
						return new WP_REST_Response(
							$this->get_authorization_server_metadata(),
							200,
							$this->get_cors_headers( [ 'Content-Type' => 'application/json; charset=utf-8' ] )
						);
					},
					'permission_callback' => '__return_true',
				],
			]
		);

		add_filter( 'rest_pre_serve_request', [ $this, 'maybe_serve_html_response' ], 10, 4 );
	}

	/**
	 * @param bool              $served
	 * @param \WP_HTTP_Response $result
	 * @param WP_REST_Request   $request
	 * @param WP_REST_Server    $server
	 */
	public function maybe_serve_html_response( $served, $result, $request, $server ): bool {
		if ( $served ) {
			return true;
		}
		$headers = method_exists( $result, 'get_headers' ) ? $result->get_headers() : [];
		$ctype   = (string) ( $headers['Content-Type'] ?? '' );
		$data    = method_exists( $result, 'get_data' ) ? $result->get_data() : null;

		if ( 0 === strpos( strtolower( $ctype ), 'text/html' ) && is_string( $data ) ) {
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return true;
		}

		return false;
	}

	public function get_protected_resource_metadata(): array {
		$issuer = rtrim( rest_url( self::REST_NAMESPACE . '/oauth' ), '/' );
		return [
			'resource'                 => rest_url( self::REST_NAMESPACE . '/mcp' ),
			'authorization_servers'    => [ $issuer ],
			'bearer_methods_supported' => [ 'header' ],
			'scopes_supported'         => Auth::ALLOWED_SCOPES,
		];
	}

	public function get_authorization_server_metadata(): array {
		$issuer = rtrim( rest_url( self::REST_NAMESPACE . '/oauth' ), '/' );
		return [
			'issuer'                                => $issuer,
			'authorization_endpoint'                => rest_url( self::REST_NAMESPACE . '/oauth/authorize' ),
			'token_endpoint'                        => rest_url( self::REST_NAMESPACE . '/oauth/token' ),
			'registration_endpoint'                 => rest_url( self::REST_NAMESPACE . '/oauth/register' ),
			'response_types_supported'              => [ 'code' ],
			'grant_types_supported'                 => [ 'authorization_code', 'refresh_token' ],
			'code_challenge_methods_supported'      => [ 'S256' ],
			'token_endpoint_auth_methods_supported' => [ 'none', 'client_secret_post', 'client_secret_basic' ],
			'scopes_supported'                      => Auth::ALLOWED_SCOPES,
		];
	}

	public function handle_options(): WP_REST_Response {
		return new WP_REST_Response( null, 204, $this->get_cors_headers() );
	}

	public function handle_register( WP_REST_Request $request ): WP_REST_Response {
		$guard_err = $this->check_server_ready();
		if ( null !== $guard_err ) {
			return $guard_err;
		}

		$rate_err = $this->check_dcr_rate_limit();
		if ( null !== $rate_err ) {
			return $rate_err;
		}

		$params = $this->parse_request_params( $request );

		$redirect_uris = $params['redirect_uris'] ?? null;
		if ( ! is_array( $redirect_uris ) || empty( $redirect_uris ) ) {
			return $this->oauth_error( 'invalid_client_metadata', 'redirect_uris must be a non-empty array of valid URLs.', 400 );
		}

		$clean_uris = [];
		foreach ( $redirect_uris as $uri ) {
			if ( ! is_string( $uri ) || ! $this->is_valid_redirect_uri( $uri ) ) {
				return $this->oauth_error( 'invalid_redirect_uri', 'Each redirect_uri must be a valid https:// URL (or http://localhost).', 400 );
			}
			$clean_uris[] = $uri;
		}

		$grant_types = $params['grant_types'] ?? [ 'authorization_code', 'refresh_token' ];
		if ( ! is_array( $grant_types ) || empty( $grant_types ) ) {
			return $this->oauth_error( 'invalid_client_metadata', 'grant_types must be a non-empty array.', 400 );
		}
		foreach ( $grant_types as $gt ) {
			if ( ! in_array( $gt, [ 'authorization_code', 'refresh_token' ], true ) ) {
				return $this->oauth_error( 'invalid_client_metadata', 'Unsupported grant_type: ' . (string) $gt, 400 );
			}
		}

		$response_types = $params['response_types'] ?? [ 'code' ];
		if ( ! is_array( $response_types ) || [ 'code' ] !== array_values( $response_types ) ) {
			return $this->oauth_error( 'invalid_client_metadata', 'response_types must be ["code"].', 400 );
		}

		$auth_method = isset( $params['token_endpoint_auth_method'] ) && is_string( $params['token_endpoint_auth_method'] )
			? $params['token_endpoint_auth_method']
			: 'none';
		if ( ! in_array( $auth_method, [ 'none', 'client_secret_post', 'client_secret_basic' ], true ) ) {
			return $this->oauth_error( 'invalid_client_metadata', 'Unsupported token_endpoint_auth_method.', 400 );
		}

		$client_name = isset( $params['client_name'] ) && is_string( $params['client_name'] ) && '' !== trim( $params['client_name'] )
			? sanitize_text_field( $params['client_name'] )
			: 'MCP OAuth Client';

		$client_id     = 'wsmcp_cli_' . bin2hex( random_bytes( 12 ) );
		$client_secret = '';
		$secret_hash   = '';

		if ( 'none' !== $auth_method ) {
			$client_secret = 'wsmcp_sec_' . bin2hex( random_bytes( 24 ) );
			$secret_hash   = hash( 'sha256', $client_secret );
		}

		$issued_at = time();
		$record    = [
			'client_id'                  => $client_id,
			'client_secret_hash'         => $secret_hash,
			'client_name'                => $client_name,
			'redirect_uris'              => array_values( array_unique( $clean_uris ) ),
			'grant_types'                => array_values( array_unique( $grant_types ) ),
			'response_types'             => [ 'code' ],
			'token_endpoint_auth_method' => $auth_method,
			'created_at'                 => $issued_at,
		];

		$clients_lock = self::LOCK_OPTION_PREFIX . 'clients';
		$lock_token   = self::acquire_atomic_lock( $clients_lock, self::LOCK_TTL_SECONDS );
		if ( null === $lock_token ) {
			return $this->oauth_error(
				'temporarily_unavailable',
				'Another OAuth client registration is currently in progress. Please retry shortly.',
				503
			);
		}

		try {
			self::flush_option_cache( self::CLIENTS_OPTION_KEY );
			$clients = get_option( self::CLIENTS_OPTION_KEY, [] );
			if ( ! is_array( $clients ) ) {
				$clients = [];
			}
			if ( count( $clients ) >= self::MAX_CLIENTS ) {
				return $this->oauth_error(
					'temporarily_unavailable',
					'Maximum registered OAuth clients capacity reached. Revoke unused clients in WordPress Settings -> SEO MCP.',
					503
				);
			}
			$clients[ $client_id ] = $record;
			$committed = self::commit_under_verified_lock(
				$clients_lock,
				$lock_token,
				static function () use ( $clients ): void {
					update_option( self::CLIENTS_OPTION_KEY, $clients, false );
				}
			);
			if ( ! $committed ) {
				return $this->oauth_error(
					'temporarily_unavailable',
					'OAuth client registration lock expired before commit. Please retry.',
					503
				);
			}
		} finally {
			self::release_atomic_lock( $clients_lock, $lock_token );
		}

		$response = [
			'client_id'                  => $client_id,
			'client_id_issued_at'        => $issued_at,
			'client_name'                => $client_name,
			'redirect_uris'              => $record['redirect_uris'],
			'grant_types'                => $record['grant_types'],
			'response_types'             => $record['response_types'],
			'token_endpoint_auth_method' => $auth_method,
		];
		if ( '' !== $client_secret ) {
			$response['client_secret']            = $client_secret;
			$response['client_secret_expires_at'] = 0;
		}

		return new WP_REST_Response(
			$response,
			201,
			$this->get_cors_headers(
				[
					'Content-Type'  => 'application/json; charset=utf-8',
					'Cache-Control' => 'no-store',
				]
			)
		);
	}

	public function handle_authorize( WP_REST_Request $request ): WP_REST_Response {
		$guard_err = $this->check_server_ready();
		if ( null !== $guard_err ) {
			return $guard_err;
		}

		$params     = $this->parse_request_params( $request );
		$req_method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : 'GET';
		$is_post    = ( 'POST' === $req_method || isset( $params['decision'] ) );

		if ( $is_post ) {
			return $this->handle_authorize_post( $params );
		}

		$client_id     = isset( $params['client_id'] ) && is_string( $params['client_id'] ) ? trim( $params['client_id'] ) : '';
		$redirect_uri  = isset( $params['redirect_uri'] ) && is_string( $params['redirect_uri'] ) ? trim( $params['redirect_uri'] ) : '';
		$response_type = isset( $params['response_type'] ) && is_string( $params['response_type'] ) ? trim( $params['response_type'] ) : '';
		$challenge     = isset( $params['code_challenge'] ) && is_string( $params['code_challenge'] ) ? trim( $params['code_challenge'] ) : '';
		$method        = isset( $params['code_challenge_method'] ) && is_string( $params['code_challenge_method'] ) ? trim( $params['code_challenge_method'] ) : '';
		$state         = isset( $params['state'] ) && is_string( $params['state'] ) ? $params['state'] : '';
		$scope         = isset( $params['scope'] ) && is_string( $params['scope'] ) ? trim( $params['scope'] ) : '';

		$client = $this->get_client( $client_id );
		if ( null === $client ) {
			return $this->oauth_error( 'invalid_client', 'Unknown or unregistered client_id.', 400 );
		}

		if ( '' === $redirect_uri || ! in_array( $redirect_uri, $client['redirect_uris'], true ) ) {
			return $this->oauth_error( 'invalid_redirect_uri', 'redirect_uri does not match registered client redirect_uris.', 400 );
		}

		if ( 'code' !== $response_type ) {
			return $this->redirect_with_error( $redirect_uri, 'unsupported_response_type', 'Only response_type=code is supported.', $state );
		}

		if ( '' === $challenge || 'S256' !== $method ) {
			return $this->redirect_with_error( $redirect_uri, 'invalid_request', 'PKCE code_challenge with code_challenge_method=S256 is required.', $state );
		}

		$scope_was_omitted = ( '' === trim( $scope ) );
		$resolved_scopes   = $this->resolve_requested_scopes( $scope );
		if ( is_wp_error( $resolved_scopes ) ) {
			return $this->redirect_with_error( $redirect_uri, 'invalid_scope', $resolved_scopes->get_error_message(), $state );
		}

		$user_id = $this->resolve_logged_in_user_id();
		if ( $user_id <= 0 ) {
			$authorize_url = rest_url( self::REST_NAMESPACE . '/oauth/authorize' );
			$query         = http_build_query(
				array_filter(
					[
						'client_id'             => $client_id,
						'redirect_uri'          => $redirect_uri,
						'response_type'         => $response_type,
						'code_challenge'        => $challenge,
						'code_challenge_method' => $method,
						'state'                 => $state,
						'scope'                 => $scope,
					],
					static fn( $v ) => '' !== $v
				)
			);
			$target_url = $authorize_url . ( '' !== $query ? '?' . $query : '' );
			$login_url  = function_exists( 'wp_login_url' ) ? wp_login_url( $target_url ) : rtrim( home_url(), '/' ) . '/wp-login.php?redirect_to=' . rawurlencode( $target_url );

			return new WP_REST_Response( null, 302, [ 'Location' => $login_url ] );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->oauth_error( 'access_denied', 'Administrator privileges (manage_options) are required.', 403 );
		}

		$auth_req_id = 'wsmcp_req_' . bin2hex( random_bytes( 16 ) );
		$req_key     = self::AUTH_REQ_TRANSIENT_PREFIX . hash( 'sha256', $auth_req_id );
		set_transient(
			$req_key,
			[
				'user_id'               => $user_id,
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => $response_type,
				'code_challenge'        => $challenge,
				'code_challenge_method' => $method,
				'state'                 => $state,
				'scope'                 => $scope,
				'resolved_scopes'       => $resolved_scopes,
				'scope_was_omitted'     => $scope_was_omitted,
				'created_at'            => time(),
			],
			self::AUTH_REQ_TTL
		);

		$html = $this->render_consent_html(
			$client,
			$auth_req_id,
			$client_id,
			$resolved_scopes,
			$scope_was_omitted
		);

		return new WP_REST_Response(
			$html,
			200,
			[
				'Content-Type'  => 'text/html; charset=utf-8',
				'Cache-Control' => 'no-store',
			]
		);
	}

	/**
	 * Handle consent form POST strictly against server-side bound authorization request.
	 */
	private function handle_authorize_post( array $params ): WP_REST_Response {
		$user_id = $this->resolve_logged_in_user_id();
		if ( $user_id <= 0 ) {
			return $this->oauth_error( 'access_denied', 'Authentication is required to submit OAuth consent.', 401 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->oauth_error( 'access_denied', 'Administrator privileges (manage_options) are required.', 403 );
		}

		$auth_req_id = isset( $params['auth_req_id'] ) && is_string( $params['auth_req_id'] ) ? trim( $params['auth_req_id'] ) : '';
		if ( '' === $auth_req_id ) {
			return $this->oauth_error( 'invalid_request', 'Missing authorization request binding (auth_req_id). Restart authorization from your AI client.', 400 );
		}

		$nonce = isset( $params['_seo_mcp_nonce'] ) && is_string( $params['_seo_mcp_nonce'] ) ? $params['_seo_mcp_nonce'] : '';
		if ( function_exists( 'wp_verify_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_seo_mcp_oauth_consent_' . $auth_req_id ) ) {
			return $this->oauth_error( 'invalid_request', 'Invalid security nonce.', 403 );
		}

		$req_hash = hash( 'sha256', $auth_req_id );
		$req_key  = self::AUTH_REQ_TRANSIENT_PREFIX . $req_hash;
		$req_lock = self::LOCK_OPTION_PREFIX . 'req_' . substr( $req_hash, 0, 16 );
		$lock_val = self::acquire_atomic_lock( $req_lock, self::LOCK_TTL_SECONDS );
		if ( null === $lock_val ) {
			return $this->oauth_error(
				'temporarily_unavailable',
				'Concurrent authorization request in progress. Please retry.',
				503
			);
		}

		try {
			self::flush_transient_cache( $req_key );
			$bound = get_transient( $req_key );
			if ( ! is_array( $bound ) ) {
				return $this->oauth_error( 'invalid_request', 'Authorization request has expired or was already used. Please restart authorization.', 400 );
			}

			if ( (int) ( $bound['user_id'] ?? 0 ) !== $user_id ) {
				return $this->oauth_error( 'access_denied', 'Authorization request is bound to a different WordPress user.', 403 );
			}

			// Atomic single-use consumption under per-request lock: prevents concurrent POST replay.
			if ( ! self::assert_atomic_lock_held( $req_lock, $lock_val ) ) {
				return $this->oauth_error( 'temporarily_unavailable', 'Authorization request lock expired. Please retry.', 503 );
			}
			delete_transient( $req_key );
		} finally {
			self::release_atomic_lock( $req_lock, $lock_val );
		}

		$created_at = (int) ( $bound['created_at'] ?? 0 );
		if ( $created_at <= 0 || ( time() - $created_at ) > self::AUTH_REQ_TTL ) {
			return $this->oauth_error( 'invalid_request', 'Authorization request has expired. Please restart authorization.', 400 );
		}

		// Reject any tampered OAuth parameter if a manipulated POST attempts to override bound values.
		$bound_keys = [ 'client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope' ];
		foreach ( $bound_keys as $bk ) {
			if ( array_key_exists( $bk, $params ) ) {
				$submitted_val = is_string( $params[ $bk ] ) ? ( 'state' === $bk ? $params[ $bk ] : trim( $params[ $bk ] ) ) : null;
				if ( null === $submitted_val || ! hash_equals( (string) ( $bound[ $bk ] ?? '' ), $submitted_val ) ) {
					return $this->oauth_error(
						'invalid_request',
						sprintf( 'Authorization request parameter "%s" does not match the original request.', $bk ),
						400
					);
				}
			}
		}

		$client_id         = (string) ( $bound['client_id'] ?? '' );
		$redirect_uri      = (string) ( $bound['redirect_uri'] ?? '' );
		$challenge         = (string) ( $bound['code_challenge'] ?? '' );
		$state             = (string) ( $bound['state'] ?? '' );
		$resolved_scopes   = is_array( $bound['resolved_scopes'] ?? null ) ? $bound['resolved_scopes'] : [ 'read_only' ];
		$scope_was_omitted = ! empty( $bound['scope_was_omitted'] );

		$client = $this->get_client( $client_id );
		if ( null === $client || ! in_array( $redirect_uri, $client['redirect_uris'], true ) ) {
			return $this->oauth_error( 'invalid_client', 'Client registration is no longer valid.', 400 );
		}

		$decision = isset( $params['decision'] ) && is_string( $params['decision'] ) ? $params['decision'] : 'deny';
		if ( 'approve' !== $decision ) {
			return $this->redirect_with_error( $redirect_uri, 'access_denied', 'User denied authorization request.', $state );
		}

		$granted_scopes = $this->resolve_consented_scopes( $resolved_scopes, $scope_was_omitted, $params );
		if ( is_wp_error( $granted_scopes ) ) {
			$err_code = $granted_scopes->get_error_code();
			if ( 'invalid_scope' === $err_code ) {
				return $this->oauth_error( 'invalid_scope', $granted_scopes->get_error_message(), 400 );
			}
			return $this->redirect_with_error( $redirect_uri, 'access_denied', $granted_scopes->get_error_message(), $state );
		}

		$code      = bin2hex( random_bytes( 24 ) );
		$code_hash = hash( 'sha256', $code );

		set_transient(
			self::CODE_TRANSIENT_PREFIX . $code_hash,
			[
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'user_id'               => $user_id,
				'scopes'                => $granted_scopes,
				'created_at'            => time(),
			],
			self::AUTH_CODE_TTL
		);

		$sep = false === strpos( $redirect_uri, '?' ) ? '?' : '&';
		$loc = $redirect_uri . $sep . http_build_query(
			array_filter(
				[
					'code'  => $code,
					'state' => $state,
				],
				static fn( $v ) => '' !== $v
			)
		);

		return new WP_REST_Response( null, 302, [ 'Location' => $loc ] );
	}

	private function resolve_logged_in_user_id(): int {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 && function_exists( 'wp_validate_auth_cookie' ) ) {
			$cookie_uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
			if ( $cookie_uid > 0 && function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( $cookie_uid );
				$user_id = $cookie_uid;
			}
		}
		return $user_id;
	}

	public function handle_token( WP_REST_Request $request ): WP_REST_Response {
		$guard_err = $this->check_server_ready();
		if ( null !== $guard_err ) {
			return $guard_err;
		}

		$params     = $this->parse_request_params( $request );
		$grant_type = isset( $params['grant_type'] ) && is_string( $params['grant_type'] ) ? trim( $params['grant_type'] ) : '';

		if ( 'authorization_code' === $grant_type ) {
			return $this->handle_authorization_code_grant( $request, $params );
		}

		if ( 'refresh_token' === $grant_type ) {
			return $this->handle_refresh_token_grant( $request, $params );
		}

		return $this->oauth_error( 'unsupported_grant_type', 'Supported grant_types: authorization_code, refresh_token.', 400 );
	}

	/**
	 * @return array{client_id: string, user_id: int, scopes: string[]}|null
	 */
	public static function validate_access_token( string $token ): ?array {
		if ( '' === $token || 0 !== strpos( $token, 'wsmcp_oa_' ) ) {
			return null;
		}

		$tokens = get_option( self::ACCESS_TOKENS_OPTION_KEY, [] );
		if ( ! is_array( $tokens ) ) {
			return null;
		}

		$hash  = hash( 'sha256', $token );
		$entry = $tokens[ $hash ] ?? null;
		if ( ! is_array( $entry ) ) {
			return null;
		}

		if ( (int) ( $entry['expires_at'] ?? 0 ) <= time() ) {
			return null;
		}

		return [
			'client_id' => (string) ( $entry['client_id'] ?? '' ),
			'user_id'   => (int) ( $entry['user_id'] ?? 0 ),
			'scopes'    => is_array( $entry['scopes'] ?? null ) ? $entry['scopes'] : [ 'read_only' ],
		];
	}

	private function handle_authorization_code_grant( WP_REST_Request $request, array $params ): WP_REST_Response {
		$code          = isset( $params['code'] ) && is_string( $params['code'] ) ? trim( $params['code'] ) : '';
		$redirect_uri  = isset( $params['redirect_uri'] ) && is_string( $params['redirect_uri'] ) ? trim( $params['redirect_uri'] ) : '';
		$code_verifier = isset( $params['code_verifier'] ) && is_string( $params['code_verifier'] ) ? trim( $params['code_verifier'] ) : '';

		[ $client_id, $client_secret ] = $this->extract_client_credentials( $request, $params );

		if ( '' === $code || '' === $redirect_uri || '' === $client_id || '' === $code_verifier ) {
			return $this->oauth_error( 'invalid_request', 'Missing required parameters (code, redirect_uri, client_id, code_verifier).', 400 );
		}

		$code_hash = hash( 'sha256', $code );
		$code_key  = self::CODE_TRANSIENT_PREFIX . $code_hash;
		$code_lock = self::LOCK_OPTION_PREFIX . 'code_' . substr( $code_hash, 0, 16 );
		$lock_val  = self::acquire_atomic_lock( $code_lock, self::LOCK_TTL_SECONDS );
		if ( null === $lock_val ) {
			return $this->oauth_error( 'temporarily_unavailable', 'Concurrent authorization code exchange in progress. Please retry.', 503 );
		}

		try {
			self::flush_transient_cache( $code_key );
			$stored = get_transient( $code_key );
			if ( is_array( $stored ) && self::assert_atomic_lock_held( $code_lock, $lock_val ) ) {
				delete_transient( $code_key );
			} elseif ( ! is_array( $stored ) ) {
				$stored = false;
			} else {
				return $this->oauth_error( 'temporarily_unavailable', 'Authorization code lock expired. Please retry.', 503 );
			}
		} finally {
			self::release_atomic_lock( $code_lock, $lock_val );
		}

		if ( ! is_array( $stored ) ) {
			return $this->oauth_error( 'invalid_grant', 'Authorization code is invalid or expired.', 400 );
		}

		if ( ! hash_equals( (string) ( $stored['client_id'] ?? '' ), $client_id ) ) {
			return $this->oauth_error( 'invalid_grant', 'client_id does not match authorization code.', 400 );
		}

		if ( ! hash_equals( (string) ( $stored['redirect_uri'] ?? '' ), $redirect_uri ) ) {
			return $this->oauth_error( 'invalid_grant', 'redirect_uri does not match authorization code.', 400 );
		}

		$client = $this->get_client( $client_id );
		if ( null === $client ) {
			return $this->oauth_error( 'invalid_client', 'Unknown client_id.', 401 );
		}

		if ( ! $this->verify_client_secret( $client, $client_secret ) ) {
			return $this->oauth_error( 'invalid_client', 'Invalid client_secret.', 401 );
		}

		if ( ! $this->verify_pkce_s256( $code_verifier, (string) ( $stored['code_challenge'] ?? '' ) ) ) {
			return $this->oauth_error( 'invalid_grant', 'PKCE code_verifier verification failed.', 400 );
		}

		$scopes  = is_array( $stored['scopes'] ?? null ) ? $stored['scopes'] : [ 'read_only' ];
		$user_id = (int) ( $stored['user_id'] ?? 0 );
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return $this->oauth_error( 'invalid_grant', 'Associated WordPress user no longer exists.', 400 );
		}

		return $this->issue_token_pair( $client_id, $user_id, $scopes );
	}

	private function handle_refresh_token_grant( WP_REST_Request $request, array $params ): WP_REST_Response {
		$refresh_token = isset( $params['refresh_token'] ) && is_string( $params['refresh_token'] ) ? trim( $params['refresh_token'] ) : '';
		[ $client_id, $client_secret ] = $this->extract_client_credentials( $request, $params );

		if ( '' === $refresh_token || '' === $client_id ) {
			return $this->oauth_error( 'invalid_request', 'Missing refresh_token or client_id.', 400 );
		}

		$client = $this->get_client( $client_id );
		if ( null === $client || ! $this->verify_client_secret( $client, $client_secret ) ) {
			return $this->oauth_error( 'invalid_client', 'Invalid client credentials.', 401 );
		}

		$hash        = hash( 'sha256', $refresh_token );
		$tokens_lock = self::LOCK_OPTION_PREFIX . 'tokens';
		$lock_token  = self::acquire_atomic_lock( $tokens_lock, self::LOCK_TTL_SECONDS );
		if ( null === $lock_token ) {
			return $this->oauth_error(
				'temporarily_unavailable',
				'Concurrent token store operation in progress. Please retry shortly.',
				503
			);
		}

		try {
			self::flush_option_cache( self::REFRESH_TOKENS_OPTION_KEY );
			self::flush_option_cache( self::ACCESS_TOKENS_OPTION_KEY );

			$refresh_tokens = get_option( self::REFRESH_TOKENS_OPTION_KEY, [] );
			if ( ! is_array( $refresh_tokens ) ) {
				$refresh_tokens = [];
			}

			$now   = time();
			$entry = $refresh_tokens[ $hash ] ?? null;

			if ( ! is_array( $entry ) ) {
				return $this->oauth_error( 'invalid_grant', 'Invalid refresh_token.', 400 );
			}

			if ( ! hash_equals( (string) ( $entry['client_id'] ?? '' ), $client_id ) ) {
				return $this->oauth_error( 'invalid_grant', 'refresh_token does not belong to client_id.', 400 );
			}

			if ( (int) ( $entry['expires_at'] ?? 0 ) <= $now ) {
				unset( $refresh_tokens[ $hash ] );
				self::commit_under_verified_lock(
					$tokens_lock,
					$lock_token,
					static function () use ( $refresh_tokens ): void {
						update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );
					}
				);
				return $this->oauth_error( 'invalid_grant', 'Refresh token has expired.', 400 );
			}

			$user_id = (int) ( $entry['user_id'] ?? 0 );
			if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
				unset( $refresh_tokens[ $hash ] );
				self::commit_under_verified_lock(
					$tokens_lock,
					$lock_token,
					static function () use ( $refresh_tokens, $user_id, $client_id ): void {
						update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );
						self::revoke_tokens_for_user_locked( $user_id, $client_id );
					}
				);
				return $this->oauth_error(
					'invalid_grant',
					'Associated WordPress user no longer exists; refresh token has been revoked.',
					400
				);
			}

			// Grace Period replay for concurrent requests or network drops during rotation.
			if ( isset( $entry['rotated_at'] ) ) {
				$grace_until = (int) ( $entry['grace_until'] ?? 0 );
				if ( $now <= $grace_until && ! empty( $entry['grace_envelope'] ) && is_array( $entry['grace_envelope'] ) && class_exists( Secret_Vault::class ) ) {
					$decrypted = Secret_Vault::decrypt( $entry['grace_envelope'], 'oauth-grace-v1' );
					if ( is_string( $decrypted ) ) {
						$cached_payload = json_decode( $decrypted, true );
						if ( is_array( $cached_payload ) && ! empty( $cached_payload['access_token'] ) && ! empty( $cached_payload['refresh_token'] ) ) {
							return $this->token_json_response( $cached_payload );
						}
					}
				}

				unset( $refresh_tokens[ $hash ] );
				self::commit_under_verified_lock(
					$tokens_lock,
					$lock_token,
					static function () use ( $refresh_tokens ): void {
						update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );
					}
				);
				return $this->oauth_error( 'invalid_grant', 'Refresh token has already been rotated or expired.', 400 );
			}

			$scopes = is_array( $entry['scopes'] ?? null ) ? $entry['scopes'] : [ 'read_only' ];

			// Commit new access token + new refresh token + rotated grace entry under verified store lock.
			$issued    = null;
			$committed = self::commit_under_verified_lock(
				$tokens_lock,
				$lock_token,
				function () use ( &$issued, $client_id, $user_id, $scopes, $hash, $entry ): void {
					$issued = $this->create_token_pair_locked( $client_id, $user_id, $scopes, $hash, $entry );
				}
			);
			if ( ! $committed || ! is_array( $issued ) ) {
				return $this->oauth_error(
					'temporarily_unavailable',
					'Token store lock expired before commit. Please retry.',
					503
				);
			}

			return $this->token_json_response( $issued );
		} finally {
			self::release_atomic_lock( $tokens_lock, $lock_token );
		}
	}

	/**
	 * @param string[] $scopes
	 */
	private function issue_token_pair( string $client_id, int $user_id, array $scopes ): WP_REST_Response {
		$tokens_lock = self::LOCK_OPTION_PREFIX . 'tokens';
		$lock_token  = self::acquire_atomic_lock( $tokens_lock, self::LOCK_TTL_SECONDS );
		if ( null === $lock_token ) {
			return $this->oauth_error(
				'temporarily_unavailable',
				'Concurrent token store operation in progress. Please retry shortly.',
				503
			);
		}

		try {
			self::flush_option_cache( self::ACCESS_TOKENS_OPTION_KEY );
			self::flush_option_cache( self::REFRESH_TOKENS_OPTION_KEY );
			$issued    = null;
			$committed = self::commit_under_verified_lock(
				$tokens_lock,
				$lock_token,
				function () use ( &$issued, $client_id, $user_id, $scopes ): void {
					$issued = $this->create_token_pair_locked( $client_id, $user_id, $scopes );
				}
			);
			if ( ! $committed || ! is_array( $issued ) ) {
				return $this->oauth_error(
					'temporarily_unavailable',
					'Token store lock expired before commit. Please retry.',
					503
				);
			}
			return $this->token_json_response( $issued );
		} finally {
			self::release_atomic_lock( $tokens_lock, $lock_token );
		}
	}

	/**
	 * Caller MUST hold LOCK_OPTION_PREFIX . 'tokens'.
	 * Optionally updates a rotated refresh token's grace envelope in the same REFRESH_TOKENS_OPTION_KEY write.
	 *
	 * @param string[]                  $scopes
	 * @param array<string, mixed>|null $rotate_old_entry
	 * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
	 */
	private function create_token_pair_locked(
		string $client_id,
		int $user_id,
		array $scopes,
		?string $rotate_old_hash = null,
		?array $rotate_old_entry = null
	): array {
		$now           = time();
		$access_token  = 'wsmcp_oa_' . bin2hex( random_bytes( 32 ) );
		$refresh_token = 'wsmcp_oar_' . bin2hex( random_bytes( 32 ) );

		$issued = [
			'access_token'  => $access_token,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TOKEN_TTL,
			'refresh_token' => $refresh_token,
			'scope'         => implode( ' ', $scopes ),
		];

		$access_tokens = get_option( self::ACCESS_TOKENS_OPTION_KEY, [] );
		if ( ! is_array( $access_tokens ) ) {
			$access_tokens = [];
		}
		foreach ( $access_tokens as $k => $v ) {
			if ( ! is_array( $v ) || (int) ( $v['expires_at'] ?? 0 ) <= $now ) {
				unset( $access_tokens[ $k ] );
			}
		}
		$access_tokens[ hash( 'sha256', $access_token ) ] = [
			'client_id'  => $client_id,
			'user_id'    => $user_id,
			'scopes'     => $scopes,
			'expires_at' => $now + self::ACCESS_TOKEN_TTL,
			'created_at' => $now,
		];
		update_option( self::ACCESS_TOKENS_OPTION_KEY, $access_tokens, false );

		$refresh_tokens = get_option( self::REFRESH_TOKENS_OPTION_KEY, [] );
		if ( ! is_array( $refresh_tokens ) ) {
			$refresh_tokens = [];
		}
		foreach ( $refresh_tokens as $k => $v ) {
			if (
				! is_array( $v )
				|| (int) ( $v['expires_at'] ?? 0 ) <= $now
				|| ( isset( $v['grace_until'] ) && (int) $v['grace_until'] <= $now )
			) {
				unset( $refresh_tokens[ $k ] );
			}
		}
		$refresh_tokens[ hash( 'sha256', $refresh_token ) ] = [
			'client_id'  => $client_id,
			'user_id'    => $user_id,
			'scopes'     => $scopes,
			'expires_at' => $now + self::REFRESH_TOKEN_TTL,
			'created_at' => $now,
		];

		if ( null !== $rotate_old_hash && null !== $rotate_old_entry ) {
			$envelope = class_exists( Secret_Vault::class )
				? Secret_Vault::encrypt( (string) wp_json_encode( $issued ), 'oauth-grace-v1' )
				: null;
			if ( is_array( $envelope ) ) {
				$rotate_old_entry['rotated_at']     = $now;
				$rotate_old_entry['grace_until']    = $now + self::REFRESH_GRACE_SECONDS;
				$rotate_old_entry['grace_envelope'] = $envelope;
				$refresh_tokens[ $rotate_old_hash ] = $rotate_old_entry;
			} else {
				unset( $refresh_tokens[ $rotate_old_hash ] );
			}
		}

		update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );

		return $issued;
	}

	private function token_json_response( array $payload ): WP_REST_Response {
		return new WP_REST_Response(
			$payload,
			200,
			$this->get_cors_headers(
				[
					'Content-Type'  => 'application/json; charset=utf-8',
					'Cache-Control' => 'no-store',
					'Pragma'        => 'no-cache',
				]
			)
		);
	}

	private function verify_pkce_s256( string $verifier, string $challenge ): bool {
		if ( strlen( $verifier ) < 43 || strlen( $verifier ) > 128 ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9\-._~]+$/', $verifier ) ) {
			return false;
		}
		$computed = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		return '' !== $challenge && hash_equals( $challenge, $computed );
	}

	/**
	 * @return array{0: string, 1: string}
	 */
	private function extract_client_credentials( WP_REST_Request $request, array $params ): array {
		$client_id     = isset( $params['client_id'] ) && is_string( $params['client_id'] ) ? trim( $params['client_id'] ) : '';
		$client_secret = isset( $params['client_secret'] ) && is_string( $params['client_secret'] ) ? trim( $params['client_secret'] ) : '';

		$auth_header = (string) $request->get_header( 'authorization' );
		if ( '' === $auth_header && ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$auth_header = (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] );
		}
		if ( preg_match( '/^\s*Basic\s+(.+)$/i', $auth_header, $m ) ) {
			$decoded = base64_decode( trim( $m[1] ), true );
			if ( is_string( $decoded ) && false !== strpos( $decoded, ':' ) ) {
				[ $basic_id, $basic_sec ] = explode( ':', $decoded, 2 );
				if ( '' === $client_id ) {
					$client_id = rawurldecode( $basic_id );
				}
				if ( '' === $client_secret ) {
					$client_secret = rawurldecode( $basic_sec );
				}
			}
		}

		return [ $client_id, $client_secret ];
	}

	private function verify_client_secret( array $client, string $provided_secret ): bool {
		$method = (string) ( $client['token_endpoint_auth_method'] ?? 'none' );
		if ( 'none' === $method ) {
			return true;
		}
		$stored_hash = (string) ( $client['client_secret_hash'] ?? '' );
		if ( '' === $stored_hash || '' === $provided_secret ) {
			return false;
		}
		return hash_equals( $stored_hash, hash( 'sha256', $provided_secret ) );
	}

	private function get_client( string $client_id ): ?array {
		if ( '' === $client_id ) {
			return null;
		}
		$clients = get_option( self::CLIENTS_OPTION_KEY, [] );
		if ( ! is_array( $clients ) || ! isset( $clients[ $client_id ] ) || ! is_array( $clients[ $client_id ] ) ) {
			return null;
		}
		return $clients[ $client_id ];
	}

	/**
	 * Resolve requested OAuth scopes with strict separation between omitted scope (safe default: read_only)
	 * and explicitly invalid/disallowed scopes (returns WP_Error: invalid_scope).
	 *
	 * @return string[]|WP_Error
	 */
	private function resolve_requested_scopes( string $scope_str ): array|WP_Error {
		$trimmed = trim( $scope_str );
		if ( '' === $trimmed ) {
			return [ 'read_only' ];
		}

		$requested = preg_split( '/\s+/', $trimmed ) ?: [];
		$unknown   = array_values( array_diff( $requested, Auth::ALLOWED_SCOPES ) );
		if ( ! empty( $unknown ) ) {
			return new WP_Error(
				'invalid_scope',
				sprintf(
					'Unknown or disallowed scope(s): %s. Supported scopes: %s.',
					implode( ', ', $unknown ),
					implode( ', ', Auth::ALLOWED_SCOPES )
				)
			);
		}

		return array_values( array_unique( $requested ) );
	}

	/**
	 * Determine final granted scopes on consent approval with zero ambiguity:
	 * - Missing or empty granted_scopes[] (even if _scope_form_submitted was removed) -> WP_Error(access_denied).
	 * - Non-array, malformed, or out-of-bounds injected scopes -> WP_Error(invalid_scope).
	 * - Omitted original scope allows only Auth::ALLOWED_SCOPES; explicit original scope allows only subsets of $resolved_scopes.
	 *
	 * @param string[]             $resolved_scopes
	 * @param array<string, mixed> $params
	 * @return string[]|WP_Error
	 */
	private function resolve_consented_scopes( array $resolved_scopes, bool $scope_was_omitted, array $params ): array|WP_Error {
		if ( ! array_key_exists( 'granted_scopes', $params ) ) {
			return new WP_Error( 'access_denied', 'No scopes were selected for authorization.' );
		}

		if ( ! is_array( $params['granted_scopes'] ) ) {
			return new WP_Error( 'invalid_scope', 'Malformed granted_scopes parameter.' );
		}

		$raw_submitted = $params['granted_scopes'];
		if ( empty( $raw_submitted ) ) {
			return new WP_Error( 'access_denied', 'No scopes were selected for authorization.' );
		}

		$allowed_pool = $scope_was_omitted ? Auth::ALLOWED_SCOPES : $resolved_scopes;
		$clean        = [];
		foreach ( $raw_submitted as $item ) {
			if ( ! is_string( $item ) ) {
				return new WP_Error( 'invalid_scope', 'Malformed scope entry in granted_scopes.' );
			}
			$sc = trim( $item );
			if ( '' === $sc || ! in_array( $sc, $allowed_pool, true ) ) {
				return new WP_Error(
					'invalid_scope',
					sprintf( 'Scope "%s" is not permitted for this authorization request.', $sc )
				);
			}
			$clean[] = $sc;
		}

		$clean = array_values( array_unique( $clean ) );
		if ( empty( $clean ) ) {
			return new WP_Error( 'access_denied', 'No scopes were selected for authorization.' );
		}

		return $clean;
	}

	private function is_valid_redirect_uri( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > 2048 || 1 === preg_match( '/[\x00-\x20\x7f]/', $uri ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && in_array( $host, [ 'localhost', '127.0.0.1', '[::1]' ], true );
	}

	/**
	 * Atomic DCR rate limiter (external object cache or single-query atomic SQL on wp_options).
	 */
	private function check_dcr_rate_limit(): ?WP_REST_Response {
		$ip        = $this->resolve_client_ip();
		$window_id = (int) floor( time() / self::DCR_RATE_LIMIT_WINDOW );
		$ip_hash   = substr( hash( 'sha256', $ip ), 0, 16 );
		$opt_name  = self::DCR_RATE_OPTION_PREFIX . $window_id . '_' . $ip_hash;

		if (
			function_exists( 'wp_using_ext_object_cache' )
			&& wp_using_ext_object_cache()
			&& function_exists( 'wp_cache_add' )
			&& function_exists( 'wp_cache_incr' )
		) {
			$group = 'wp_seo_mcp_dcr';
			wp_cache_add( $opt_name, 0, $group, self::DCR_RATE_LIMIT_WINDOW + 60 );
			$new_count = wp_cache_incr( $opt_name, 1, $group );
			if ( false !== $new_count ) {
				if ( (int) $new_count > self::DCR_RATE_LIMIT_MAX ) {
					return $this->oauth_error(
						'too_many_requests',
						'Too many OAuth client registration requests. Please try again later.',
						429
					);
				}
				return null;
			}
		}

		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = (int) $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')",
					$opt_name
				)
			);
			if ( 1 === $inserted ) {
				$this->prune_stale_dcr_windows( $window_id );
				return null;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$updated = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
					$opt_name,
					self::DCR_RATE_LIMIT_MAX
				)
			);
			if ( 1 === $updated ) {
				return null;
			}

			return $this->oauth_error(
				'too_many_requests',
				'Too many OAuth client registration requests. Please try again later.',
				429
			);
		}

		return null;
	}

	private function prune_stale_dcr_windows( int $current_window_id ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return;
		}
		$all_like     = $wpdb->esc_like( self::DCR_RATE_OPTION_PREFIX ) . '%';
		$current_like = $wpdb->esc_like( self::DCR_RATE_OPTION_PREFIX . $current_window_id . '_' ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s LIMIT 50",
				$all_like,
				$current_like
			)
		);
	}

	/**
	 * Resolve client IP without trusting X-Forwarded-For unless REMOTE_ADDR belongs to explicitly
	 * configured trusted proxy infrastructure (WP_SEO_MCP_TRUSTED_PROXIES / wp_seo_mcp_trusted_proxies).
	 */
	public function resolve_client_ip(): string {
		$remote_raw  = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$remote_addr = false !== filter_var( $remote_raw, FILTER_VALIDATE_IP ) ? $remote_raw : '';

		if ( '' === $remote_addr ) {
			return 'cli';
		}

		$trusted_proxies = $this->get_trusted_proxies();
		if ( empty( $trusted_proxies ) || ! $this->ip_in_list( $remote_addr, $trusted_proxies ) ) {
			return $remote_addr;
		}

		$xff_raw = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		if ( '' === $xff_raw ) {
			return $remote_addr;
		}

		$chain = array_reverse( array_map( 'trim', explode( ',', $xff_raw ) ) );
		foreach ( $chain as $hop ) {
			if ( false === filter_var( $hop, FILTER_VALIDATE_IP ) ) {
				continue;
			}
			if ( ! $this->ip_in_list( $hop, $trusted_proxies ) ) {
				return $hop;
			}
		}

		return $remote_addr;
	}

	/**
	 * @return string[]
	 */
	private function get_trusted_proxies(): array {
		$raw = [];
		if ( defined( 'WP_SEO_MCP_TRUSTED_PROXIES' ) ) {
			$const = WP_SEO_MCP_TRUSTED_PROXIES;
			if ( is_string( $const ) ) {
				$raw = array_map( 'trim', explode( ',', $const ) );
			} elseif ( is_array( $const ) ) {
				$raw = array_map( 'strval', $const );
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wp_seo_mcp_trusted_proxies', $raw );
			if ( is_array( $filtered ) ) {
				$raw = array_map( 'strval', $filtered );
			}
		}
		return array_values( array_filter( array_map( 'trim', $raw ), static fn( string $v ): bool => '' !== $v ) );
	}

	/**
	 * @param string[] $entries Exact IPv4/IPv6 addresses or CIDR ranges.
	 */
	private function ip_in_list( string $ip, array $entries ): bool {
		$ip_bin = @inet_pton( $ip );
		if ( false === $ip_bin ) {
			return false;
		}

		foreach ( $entries as $entry ) {
			if ( ! str_contains( $entry, '/' ) ) {
				$entry_bin = @inet_pton( $entry );
				if ( false !== $entry_bin && $entry_bin === $ip_bin ) {
					return true;
				}
				continue;
			}

			[ $subnet, $prefix_raw ] = explode( '/', $entry, 2 );
			$sub_bin = @inet_pton( trim( $subnet ) );
			if ( false === $sub_bin || strlen( $sub_bin ) !== strlen( $ip_bin ) || ! ctype_digit( trim( $prefix_raw ) ) ) {
				continue;
			}

			$max_bits = strlen( $ip_bin ) * 8;
			$prefix   = (int) trim( $prefix_raw );
			if ( $prefix < 0 || $prefix > $max_bits ) {
				continue;
			}

			$full_bytes = intdiv( $prefix, 8 );
			$rem_bits   = $prefix % 8;
			if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $sub_bin, 0, $full_bytes ) ) {
				continue;
			}
			if ( $rem_bits > 0 ) {
				$mask = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
				if ( ( ord( $ip_bin[ $full_bytes ] ) & $mask ) !== ( ord( $sub_bin[ $full_bytes ] ) & $mask ) ) {
					continue;
				}
			}
			return true;
		}

		return false;
	}

	/**
	 * Acquire an owner-identified atomic lock backed strictly by MySQL {$wpdb->options}.
	 *
	 * Why DB-backed even when Redis/Memcached is enabled:
	 * WordPress wp_cache_* lacks an atomic compare-and-delete primitive, and object caches may evict
	 * keys under memory pressure. MySQL INSERT IGNORE + conditional UPDATE + WHERE option_value = %s
	 * DELETE guarantee single-query atomic takeover and owner-verified release across all hosts.
	 *
	 * @return string|null Exact lock value ("{expires_at}:{owner_token}") on success, or null on failure.
	 */
	public static function acquire_atomic_lock( string $lock_key, int $ttl_sec = self::LOCK_TTL_SECONDS, int $max_wait_ms = 1500 ): ?string {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return null;
		}

		$owner_token = bin2hex( random_bytes( 8 ) );
		$deadline    = microtime( true ) + ( max( 0, $max_wait_ms ) / 1000.0 );

		do {
			$now        = time();
			$expires_at = $now + max( 1, $ttl_sec );
			$lock_value = $expires_at . ':' . $owner_token;

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$inserted = (int) $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$lock_key,
					$lock_value
				)
			);
			if ( 1 === $inserted ) {
				return $lock_value;
			}

			// Atomic stale-lock takeover: strictly compares parsed expiration timestamp before ':'.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$taken = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d",
					$lock_value,
					$lock_key,
					$now
				)
			);
			if ( 1 === $taken ) {
				return $lock_value;
			}

			if ( $max_wait_ms <= 0 || microtime( true ) >= $deadline ) {
				break;
			}
			usleep( 50000 );
		} while ( microtime( true ) < $deadline );

		return null;
	}

	/**
	 * Atomically release a lock ONLY if the stored option_value still matches the caller's exact lock_value.
	 * Prevents a stalled worker whose lock expired from deleting another worker's active lock.
	 */
	public static function release_atomic_lock( string $lock_key, string $lock_value ): bool {
		if ( '' === $lock_key || '' === $lock_value ) {
			return false;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$lock_key,
				$lock_value
			)
		);

		return 1 === $deleted;
	}

	/**
	 * Verify that the caller still owns an unexpired lock in {$wpdb->options}.
	 * When called inside a MySQL InnoDB transaction, SELECT ... FOR UPDATE fences out
	 * concurrent stale-lock takeovers until COMMIT/ROLLBACK completes.
	 */
	public static function assert_atomic_lock_held( string $lock_key, string $lock_value ): bool {
		if ( '' === $lock_key || '' === $lock_value || ! str_contains( $lock_value, ':' ) ) {
			return false;
		}

		$expires_at = (int) explode( ':', $lock_value, 2 )[0];
		if ( $expires_at <= time() ) {
			return false;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stored = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
				$lock_key
			)
		);

		return is_string( $stored ) && hash_equals( $lock_value, $stored );
	}

	/**
	 * Execute a write callback inside a database transaction fenced by owner-verified lock check.
	 * Prevents a stalled worker whose lease expired from overwriting newer state committed by another worker.
	 */
	public static function commit_under_verified_lock( string $lock_key, string $lock_value, callable $writer ): bool {
		global $wpdb;
		$has_db = isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options );

		if ( $has_db ) {
			$wpdb->query( 'START TRANSACTION' );
		}

		try {
			if ( ! self::assert_atomic_lock_held( $lock_key, $lock_value ) ) {
				if ( $has_db ) {
					$wpdb->query( 'ROLLBACK' );
				}
				return false;
			}

			$writer();

			if ( $has_db ) {
				$wpdb->query( 'COMMIT' );
			}
			return true;
		} catch ( \Throwable $e ) {
			if ( $has_db ) {
				$wpdb->query( 'ROLLBACK' );
			}
			throw $e;
		}
	}

	private static function flush_option_cache( string $option_key ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	private static function flush_transient_cache( string $transient_key ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( '_transient_' . $transient_key, 'options' );
			wp_cache_delete( '_transient_timeout_' . $transient_key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Revoke all stored OAuth access and refresh tokens bound to a specific WordPress user
	 * (optionally scoped to a single client_id). Acquires and verifies the shared token store lock.
	 */
	public static function revoke_tokens_for_user( int $user_id, string $client_id = '' ): int {
		$tokens_lock = self::LOCK_OPTION_PREFIX . 'tokens';
		$lock_token  = self::acquire_atomic_lock( $tokens_lock, self::LOCK_TTL_SECONDS );
		if ( null === $lock_token ) {
			return 0;
		}

		try {
			self::flush_option_cache( self::ACCESS_TOKENS_OPTION_KEY );
			self::flush_option_cache( self::REFRESH_TOKENS_OPTION_KEY );
			$revoked   = 0;
			$committed = self::commit_under_verified_lock(
				$tokens_lock,
				$lock_token,
				static function () use ( &$revoked, $user_id, $client_id ): void {
					$revoked = self::revoke_tokens_for_user_locked( $user_id, $client_id );
				}
			);
			return $committed ? $revoked : 0;
		} finally {
			self::release_atomic_lock( $tokens_lock, $lock_token );
		}
	}

	/**
	 * Caller MUST hold LOCK_OPTION_PREFIX . 'tokens'.
	 */
	private static function revoke_tokens_for_user_locked( int $user_id, string $client_id = '' ): int {
		$revoked = 0;
		foreach ( [ self::ACCESS_TOKENS_OPTION_KEY, self::REFRESH_TOKENS_OPTION_KEY ] as $opt_key ) {
			$tokens = get_option( $opt_key, [] );
			if ( ! is_array( $tokens ) ) {
				continue;
			}
			$changed = false;
			foreach ( $tokens as $hash => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				if ( (int) ( $entry['user_id'] ?? -1 ) !== $user_id ) {
					continue;
				}
				if ( '' !== $client_id && ! hash_equals( $client_id, (string) ( $entry['client_id'] ?? '' ) ) ) {
					continue;
				}
				unset( $tokens[ $hash ] );
				$changed = true;
				$revoked++;
			}
			if ( $changed ) {
				update_option( $opt_key, $tokens, false );
			}
		}
		return $revoked;
	}

	private function check_server_ready(): ?WP_REST_Response {
		$settings = get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return $this->oauth_error( 'server_disabled', 'SEO MCP server is currently disabled in WordPress settings.', 503 );
		}
		$auth = new Auth();
		if ( ! $auth->is_secure_transport( $settings ) ) {
			return $this->oauth_error( 'insecure_transport', 'HTTPS is required for OAuth endpoints.', 403 );
		}
		return null;
	}

	private function parse_request_params( WP_REST_Request $request ): array {
		$params = [];
		if ( method_exists( $request, 'get_query_params' ) ) {
			$qp = $request->get_query_params();
			if ( is_array( $qp ) ) {
				$params = array_merge( $params, $qp );
			}
		}
		if ( method_exists( $request, 'get_body_params' ) ) {
			$bp = $request->get_body_params();
			if ( is_array( $bp ) ) {
				$params = array_merge( $params, $bp );
			}
		}

		$raw = $request->get_body();
		if ( '' !== trim( $raw ) ) {
			$json = json_decode( $raw, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $json ) ) {
				$params = array_merge( $params, $json );
			} else {
				parse_str( $raw, $form );
				if ( is_array( $form ) && ! empty( $form ) ) {
					$params = array_merge( $params, $form );
				}
			}
		}

		return $params;
	}

	private function redirect_with_error( string $redirect_uri, string $error, string $description, string $state = '' ): WP_REST_Response {
		$sep = false === strpos( $redirect_uri, '?' ) ? '?' : '&';
		$loc = $redirect_uri . $sep . http_build_query(
			array_filter(
				[
					'error'             => $error,
					'error_description' => $description,
					'state'             => $state,
				],
				static fn( $v ) => '' !== $v
			)
		);
		return new WP_REST_Response( null, 302, [ 'Location' => $loc ] );
	}

	private function oauth_error( string $error, string $description, int $status ): WP_REST_Response {
		return new WP_REST_Response(
			[
				'error'             => $error,
				'error_description' => $description,
			],
			$status,
			$this->get_cors_headers(
				[
					'Content-Type'  => 'application/json; charset=utf-8',
					'Cache-Control' => 'no-store',
				]
			)
		);
	}

	/**
	 * @param string[] $resolved_scopes
	 */
	private function render_consent_html(
		array $client,
		string $auth_req_id,
		string $client_id,
		array $resolved_scopes = [ 'read_only' ],
		bool $scope_was_omitted = false
	): string {
		$site_name   = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress';
		$client_name = (string) ( $client['client_name'] ?? 'MCP Client' );
		$nonce       = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_seo_mcp_oauth_consent_' . $auth_req_id ) : 'test-nonce';
		$action_url  = rest_url( self::REST_NAMESPACE . '/oauth/authorize' );

		$scope_descriptions = [
			'read_only'       => 'Read-only SEO audits, site health reports, and Search Console metrics',
			'meta_write'      => 'Update SEO metadata, media alt texts, social tags, and schema overrides',
			'content_write'   => 'Edit Elementor/Gutenberg text, internal links, and WooCommerce product copy',
			'technical_admin' => 'Manage redirects, robots directives, AI crawler rules, and webhooks (high privilege)',
		];

		$hidden_fields  = sprintf( '<input type="hidden" name="auth_req_id" value="%s" />' . "\n", esc_attr( $auth_req_id ) );
		$hidden_fields .= sprintf( '<input type="hidden" name="_seo_mcp_nonce" value="%s" />' . "\n", esc_attr( $nonce ) );
		$hidden_fields .= '<input type="hidden" name="_scope_form_submitted" value="1" />';

		$scope_items_html = '';
		if ( $scope_was_omitted ) {
			$scope_items_html .= '<p class="scope-note">This client did not request specific scopes. For safety, only <code>read_only</code> is selected by default. Check additional permissions only if needed:</p>';
			foreach ( Auth::ALLOWED_SCOPES as $sc ) {
				$checked           = ( 'read_only' === $sc ) ? ' checked' : '';
				$desc              = $scope_descriptions[ $sc ] ?? $sc;
				$scope_items_html .= '<label class="scope-row"><input type="checkbox" name="granted_scopes[]" value="' . esc_attr( $sc ) . '"' . $checked . ' /> <span><code>' . esc_html( $sc ) . '</code> — ' . esc_html( $desc ) . '</span></label>';
			}
		} else {
			foreach ( $resolved_scopes as $sc ) {
				$desc              = $scope_descriptions[ $sc ] ?? $sc;
				$scope_items_html .= '<label class="scope-row"><input type="checkbox" name="granted_scopes[]" value="' . esc_attr( $sc ) . '" checked /> <span><code>' . esc_html( $sc ) . '</code> — ' . esc_html( $desc ) . '</span></label>';
			}
		}

		return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>Authorize ' . esc_html( $client_name ) . ' — WP SEO MCP</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f0f0f1;color:#1d2327;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;}
.card{background:#fff;border:1px solid #dcdcde;border-radius:8px;max-width:500px;width:100%;padding:28px;box-shadow:0 2px 8px rgba(0,0,0,.06);}
h1{font-size:20px;margin:0 0 12px;}
p{font-size:14px;line-height:1.5;color:#50575e;}
.meta{background:#f6f7f7;border-radius:6px;padding:12px 14px;margin:16px 0;font-size:13px;}
.scope-note{font-size:12px;margin:8px 0;color:#50575e;}
.scope-row{display:flex;gap:8px;align-items:flex-start;margin:8px 0;font-size:13px;line-height:1.4;cursor:pointer;}
.actions{display:flex;gap:12px;margin-top:20px;}
button{flex:1;padding:10px 16px;border-radius:6px;font-size:14px;font-weight:600;cursor:pointer;border:1px solid transparent;}
.approve{background:#2271b1;color:#fff;}
.deny{background:#fff;color:#d63638;border-color:#d63638;}
</style>
</head>
<body>
<div class="card">
<h1>Authorize MCP Client</h1>
<p><strong>' . esc_html( $client_name ) . '</strong> is requesting access to <strong>' . esc_html( $site_name ) . '</strong> via WP SEO MCP.</p>
<form method="post" action="' . esc_url( $action_url ) . '">
<div class="meta">
<div><strong>Client ID:</strong> <code>' . esc_html( $client_id ) . '</code></div>
<div style="margin-top:8px;"><strong>Resolved Scopes:</strong></div>
' . $scope_items_html . '
</div>
' . $hidden_fields . '
<div class="actions">
<button type="submit" name="decision" value="approve" class="approve">Approve</button>
<button type="submit" name="decision" value="deny" class="deny">Deny</button>
</div>
</form>
</div>
</body>
</html>';
	}

	/**
	 * @param mixed $data
	 */
	private function send_json_and_exit( $data, int $status ): void {
		if ( ! headers_sent() ) {
			status_header( $status );
			foreach ( $this->get_cors_headers( [ 'Content-Type' => 'application/json; charset=utf-8' ] ) as $k => $v ) {
				header( "{$k}: {$v}" );
			}
		}
		if ( null !== $data ) {
			echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		exit;
	}

	/**
	 * دریافت فهرست کلاینت‌های ثبت‌شده (DCR) به‌همراه شمارنده توکن‌های فعال (بدون افشای Secret/Hash).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_clients(): array {
		$clients = get_option( self::CLIENTS_OPTION_KEY, [] );
		if ( ! is_array( $clients ) ) {
			return [];
		}

		$now           = time();
		$access_tokens = get_option( self::ACCESS_TOKENS_OPTION_KEY, [] );
		$token_counts  = [];
		if ( is_array( $access_tokens ) ) {
			foreach ( $access_tokens as $t ) {
				if ( is_array( $t ) && (int) ( $t['expires_at'] ?? 0 ) > $now ) {
					$cid                  = (string) ( $t['client_id'] ?? '' );
					$token_counts[ $cid ] = ( $token_counts[ $cid ] ?? 0 ) + 1;
				}
			}
		}

		$out = [];
		foreach ( $clients as $cid => $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$id    = (string) ( $c['client_id'] ?? $cid );
			$out[] = [
				'client_id'                  => $id,
				'client_name'                => (string) ( $c['client_name'] ?? 'MCP Client' ),
				'redirect_uris'              => is_array( $c['redirect_uris'] ?? null ) ? array_values( $c['redirect_uris'] ) : [],
				'token_endpoint_auth_method' => (string) ( $c['token_endpoint_auth_method'] ?? 'none' ),
				'created_at'                 => (int) ( $c['created_at'] ?? 0 ),
				'active_access_tokens'       => (int) ( $token_counts[ $id ] ?? 0 ),
			];
		}

		return $out;
	}

	/**
	 * لغو دسترسی کامل یک کلاینت OAuth و حذف تمام Access/Refresh Tokenهای مرتبط با آن.
	 * Strict global lock ordering: LOCK_CLIENTS -> LOCK_TOKENS (acquired BEFORE any write to prevent partial revocation).
	 */
	public static function revoke_client( string $client_id ): bool {
		$client_id = trim( $client_id );
		if ( '' === $client_id ) {
			return false;
		}

		$clients_lock  = self::LOCK_OPTION_PREFIX . 'clients';
		$clients_token = self::acquire_atomic_lock( $clients_lock, self::LOCK_TTL_SECONDS );
		if ( null === $clients_token ) {
			return false;
		}

		$tokens_lock  = self::LOCK_OPTION_PREFIX . 'tokens';
		$tokens_token = null;

		try {
			$tokens_token = self::acquire_atomic_lock( $tokens_lock, self::LOCK_TTL_SECONDS );
			if ( null === $tokens_token ) {
				return false;
			}

			self::flush_option_cache( self::CLIENTS_OPTION_KEY );
			self::flush_option_cache( self::ACCESS_TOKENS_OPTION_KEY );
			self::flush_option_cache( self::REFRESH_TOKENS_OPTION_KEY );

			$clients = get_option( self::CLIENTS_OPTION_KEY, [] );
			if ( ! is_array( $clients ) || ! isset( $clients[ $client_id ] ) ) {
				return false;
			}

			unset( $clients[ $client_id ] );

			return self::commit_under_verified_lock(
				$clients_lock,
				$clients_token,
				static function () use ( $clients, $client_id, $tokens_lock, $tokens_token ): void {
					if ( ! self::assert_atomic_lock_held( $tokens_lock, (string) $tokens_token ) ) {
						throw new \RuntimeException( 'Token store lock expired during client revocation.' );
					}
					update_option( self::CLIENTS_OPTION_KEY, $clients, false );
					foreach ( [ self::ACCESS_TOKENS_OPTION_KEY, self::REFRESH_TOKENS_OPTION_KEY ] as $opt_key ) {
						$tokens = get_option( $opt_key, [] );
						if ( ! is_array( $tokens ) ) {
							continue;
						}
						$changed = false;
						foreach ( $tokens as $hash => $entry ) {
							if ( is_array( $entry ) && hash_equals( $client_id, (string) ( $entry['client_id'] ?? '' ) ) ) {
								unset( $tokens[ $hash ] );
								$changed = true;
							}
						}
						if ( $changed ) {
							update_option( $opt_key, $tokens, false );
						}
					}
				}
			);
		} catch ( \RuntimeException $e ) {
			return false;
		} finally {
			if ( null !== $tokens_token ) {
				self::release_atomic_lock( $tokens_lock, $tokens_token );
			}
			self::release_atomic_lock( $clients_lock, $clients_token );
		}
	}

	/**
	 * آمار توکن‌های فعال و منقضی‌شده OAuth 2.1.
	 *
	 * @return array{active_access: int, expired_access: int, active_refresh: int, expired_refresh: int}
	 */
	public static function get_token_stats(): array {
		$now   = time();
		$stats = [
			'active_access'   => 0,
			'expired_access'  => 0,
			'active_refresh'  => 0,
			'expired_refresh' => 0,
		];

		$access = get_option( self::ACCESS_TOKENS_OPTION_KEY, [] );
		if ( is_array( $access ) ) {
			foreach ( $access as $entry ) {
				if ( is_array( $entry ) && (int) ( $entry['expires_at'] ?? 0 ) > $now ) {
					$stats['active_access']++;
				} else {
					$stats['expired_access']++;
				}
			}
		}

		$refresh = get_option( self::REFRESH_TOKENS_OPTION_KEY, [] );
		if ( is_array( $refresh ) ) {
			foreach ( $refresh as $entry ) {
				$is_expired = ! is_array( $entry )
					|| (int) ( $entry['expires_at'] ?? 0 ) <= $now
					|| ( isset( $entry['grace_until'] ) && (int) $entry['grace_until'] <= $now );
				if ( $is_expired ) {
					$stats['expired_refresh']++;
				} else {
					$stats['active_refresh']++;
				}
			}
		}

		return $stats;
	}

	/**
	 * پاکسازی تمام Access/Refresh Tokenهای منقضی یا دارای Grace منقضی‌شده.
	 *
	 * @return array{pruned_access: int, pruned_refresh: int}
	 */
	public static function prune_expired_tokens(): array {
		$tokens_lock  = self::LOCK_OPTION_PREFIX . 'tokens';
		$tokens_token = self::acquire_atomic_lock( $tokens_lock, self::LOCK_TTL_SECONDS );
		if ( null === $tokens_token ) {
			return [
				'pruned_access'  => 0,
				'pruned_refresh' => 0,
			];
		}

		try {
			self::flush_option_cache( self::ACCESS_TOKENS_OPTION_KEY );
			self::flush_option_cache( self::REFRESH_TOKENS_OPTION_KEY );

			$now            = time();
			$pruned_access  = 0;
			$pruned_refresh = 0;

			$committed = self::commit_under_verified_lock(
				$tokens_lock,
				$tokens_token,
				static function () use ( &$pruned_access, &$pruned_refresh, $now ): void {
					$access = get_option( self::ACCESS_TOKENS_OPTION_KEY, [] );
					if ( is_array( $access ) ) {
						foreach ( $access as $k => $v ) {
							if ( ! is_array( $v ) || (int) ( $v['expires_at'] ?? 0 ) <= $now ) {
								unset( $access[ $k ] );
								$pruned_access++;
							}
						}
						if ( $pruned_access > 0 ) {
							update_option( self::ACCESS_TOKENS_OPTION_KEY, $access, false );
						}
					}

					$refresh = get_option( self::REFRESH_TOKENS_OPTION_KEY, [] );
					if ( is_array( $refresh ) ) {
						foreach ( $refresh as $k => $v ) {
							if (
								! is_array( $v )
								|| (int) ( $v['expires_at'] ?? 0 ) <= $now
								|| ( isset( $v['grace_until'] ) && (int) $v['grace_until'] <= $now )
							) {
								unset( $refresh[ $k ] );
								$pruned_refresh++;
							}
						}
						if ( $pruned_refresh > 0 ) {
							update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh, false );
						}
					}
				}
			);

			return [
				'pruned_access'  => $committed ? $pruned_access : 0,
				'pruned_refresh' => $committed ? $pruned_refresh : 0,
			];
		} finally {
			self::release_atomic_lock( $tokens_lock, $tokens_token );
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
