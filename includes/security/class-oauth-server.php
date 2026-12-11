<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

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
	public const CODE_TRANSIENT_PREFIX    = 'wp_seo_mcp_oauth_code_';
	public const ACCESS_TOKEN_TTL         = 3600;
	public const REFRESH_TOKEN_TTL        = 2592000;
	public const REFRESH_GRACE_SECONDS    = 60;
	public const AUTH_CODE_TTL            = 300;
	public const MAX_CLIENTS              = 100;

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

		$clients = get_option( self::CLIENTS_OPTION_KEY, [] );
		if ( ! is_array( $clients ) ) {
			$clients = [];
		}
		if ( count( $clients ) >= self::MAX_CLIENTS ) {
			$clients = array_slice( $clients, -( self::MAX_CLIENTS - 1 ), null, true );
		}
		$clients[ $client_id ] = $record;
		update_option( self::CLIENTS_OPTION_KEY, $clients, false );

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

		$params = $this->parse_request_params( $request );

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

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 && function_exists( 'wp_validate_auth_cookie' ) ) {
			$cookie_uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
			if ( $cookie_uid > 0 && function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( $cookie_uid );
				$user_id = $cookie_uid;
			}
		}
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

		$req_method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : 'GET';
		if ( 'POST' === $req_method || isset( $params['decision'] ) ) {
			$nonce = isset( $params['_seo_mcp_nonce'] ) && is_string( $params['_seo_mcp_nonce'] ) ? $params['_seo_mcp_nonce'] : '';
			if ( function_exists( 'wp_verify_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_seo_mcp_oauth_consent' ) ) {
				return $this->oauth_error( 'invalid_request', 'Invalid security nonce.', 403 );
			}

			$decision = isset( $params['decision'] ) && is_string( $params['decision'] ) ? $params['decision'] : 'deny';
			if ( 'approve' !== $decision ) {
				return $this->redirect_with_error( $redirect_uri, 'access_denied', 'User denied authorization request.', $state );
			}

			$granted_scopes = $this->resolve_requested_scopes( $scope );
			$code           = bin2hex( random_bytes( 24 ) );
			$code_hash      = hash( 'sha256', $code );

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

		$html = $this->render_consent_html(
			$client,
			[
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'response_type'         => $response_type,
				'code_challenge'        => $challenge,
				'code_challenge_method' => $method,
				'state'                 => $state,
				'scope'                 => $scope,
			]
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
			'scopes'    => is_array( $entry['scopes'] ?? null ) ? $entry['scopes'] : Auth::ALLOWED_SCOPES,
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

		$code_key = self::CODE_TRANSIENT_PREFIX . hash( 'sha256', $code );
		$stored   = get_transient( $code_key );
		delete_transient( $code_key );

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

		$scopes  = is_array( $stored['scopes'] ?? null ) ? $stored['scopes'] : Auth::ALLOWED_SCOPES;
		$user_id = (int) ( $stored['user_id'] ?? 0 );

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

		$refresh_tokens = get_option( self::REFRESH_TOKENS_OPTION_KEY, [] );
		if ( ! is_array( $refresh_tokens ) ) {
			$refresh_tokens = [];
		}

		$now   = time();
		$hash  = hash( 'sha256', $refresh_token );
		$entry = $refresh_tokens[ $hash ] ?? null;

		if ( ! is_array( $entry ) ) {
			return $this->oauth_error( 'invalid_grant', 'Invalid refresh_token.', 400 );
		}

		if ( ! hash_equals( (string) ( $entry['client_id'] ?? '' ), $client_id ) ) {
			return $this->oauth_error( 'invalid_grant', 'refresh_token does not belong to client_id.', 400 );
		}

		if ( (int) ( $entry['expires_at'] ?? 0 ) <= $now ) {
			unset( $refresh_tokens[ $hash ] );
			update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );
			return $this->oauth_error( 'invalid_grant', 'Refresh token has expired.', 400 );
		}

		// پشتیبانی از Grace Period برای درخواست‌های هم‌زمان یا قطعی شبکه حین چرخش رفرش‌توکن.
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
			update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );
			return $this->oauth_error( 'invalid_grant', 'Refresh token has already been rotated or expired.', 400 );
		}

		$scopes  = is_array( $entry['scopes'] ?? null ) ? $entry['scopes'] : Auth::ALLOWED_SCOPES;
		$user_id = (int) ( $entry['user_id'] ?? 0 );

		$issued = $this->create_token_pair( $client_id, $user_id, $scopes );

		$refresh_tokens = get_option( self::REFRESH_TOKENS_OPTION_KEY, [] );
		if ( ! is_array( $refresh_tokens ) ) {
			$refresh_tokens = [];
		}

		$envelope = class_exists( Secret_Vault::class )
			? Secret_Vault::encrypt( (string) wp_json_encode( $issued ), 'oauth-grace-v1' )
			: null;

		if ( is_array( $envelope ) ) {
			$entry['rotated_at']     = $now;
			$entry['grace_until']    = $now + self::REFRESH_GRACE_SECONDS;
			$entry['grace_envelope'] = $envelope;
			$refresh_tokens[ $hash ] = $entry;
		} else {
			unset( $refresh_tokens[ $hash ] );
		}
		update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );

		return $this->token_json_response( $issued );
	}

	/**
	 * @param string[] $scopes
	 */
	private function issue_token_pair( string $client_id, int $user_id, array $scopes ): WP_REST_Response {
		return $this->token_json_response( $this->create_token_pair( $client_id, $user_id, $scopes ) );
	}

	/**
	 * @param string[] $scopes
	 * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
	 */
	private function create_token_pair( string $client_id, int $user_id, array $scopes ): array {
		$now           = time();
		$access_token  = 'wsmcp_oa_' . bin2hex( random_bytes( 32 ) );
		$refresh_token = 'wsmcp_oar_' . bin2hex( random_bytes( 32 ) );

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
		update_option( self::REFRESH_TOKENS_OPTION_KEY, $refresh_tokens, false );

		return [
			'access_token'  => $access_token,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TOKEN_TTL,
			'refresh_token' => $refresh_token,
			'scope'         => implode( ' ', $scopes ),
		];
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
	 * @return string[]
	 */
	private function resolve_requested_scopes( string $scope_str ): array {
		if ( '' === trim( $scope_str ) ) {
			return Auth::ALLOWED_SCOPES;
		}
		$requested = preg_split( '/\s+/', trim( $scope_str ) );
		$matched   = array_values( array_intersect( $requested ?: [], Auth::ALLOWED_SCOPES ) );
		return ! empty( $matched ) ? $matched : Auth::ALLOWED_SCOPES;
	}

	private function is_valid_redirect_uri( string $uri ): bool {
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && in_array( $host, [ 'localhost', '127.0.0.1', '[::1]' ], true );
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

	private function render_consent_html( array $client, array $oauth_params ): string {
		$site_name   = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress';
		$client_name = (string) ( $client['client_name'] ?? 'MCP Client' );
		$nonce       = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_seo_mcp_oauth_consent' ) : 'test-nonce';
		$action_url  = rest_url( self::REST_NAMESPACE . '/oauth/authorize' );

		$hidden_fields = '';
		foreach ( $oauth_params as $k => $v ) {
			if ( '' !== (string) $v ) {
				$hidden_fields .= sprintf(
					'<input type="hidden" name="%s" value="%s" />' . "\n",
					esc_attr( (string) $k ),
					esc_attr( (string) $v )
				);
			}
		}
		$hidden_fields .= sprintf( '<input type="hidden" name="_seo_mcp_nonce" value="%s" />', esc_attr( $nonce ) );

		return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>Authorize ' . esc_html( $client_name ) . ' — WP SEO MCP</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f0f0f1;color:#1d2327;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;}
.card{background:#fff;border:1px solid #dcdcde;border-radius:8px;max-width:460px;width:100%;padding:28px;box-shadow:0 2px 8px rgba(0,0,0,.06);}
h1{font-size:20px;margin:0 0 12px;}
p{font-size:14px;line-height:1.5;color:#50575e;}
.meta{background:#f6f7f7;border-radius:6px;padding:12px 14px;margin:16px 0;font-size:13px;}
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
<div class="meta">
<div><strong>Client ID:</strong> <code>' . esc_html( (string) $oauth_params['client_id'] ) . '</code></div>
<div><strong>Permissions:</strong> Audit SEO, manage metadata, schema, and redirects</div>
</div>
<form method="post" action="' . esc_url( $action_url ) . '">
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
	 */
	public static function revoke_client( string $client_id ): bool {
		$client_id = trim( $client_id );
		if ( '' === $client_id ) {
			return false;
		}

		$clients = get_option( self::CLIENTS_OPTION_KEY, [] );
		if ( ! is_array( $clients ) || ! isset( $clients[ $client_id ] ) ) {
			return false;
		}

		unset( $clients[ $client_id ] );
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

		return true;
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
		$now            = time();
		$pruned_access  = 0;
		$pruned_refresh = 0;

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

		return [
			'pruned_access'  => $pruned_access,
			'pruned_refresh' => $pruned_refresh,
		];
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	private function get_cors_headers( array $extra = [] ): array {
		return Auth::build_cors_headers( $extra );
	}
}
