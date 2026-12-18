<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use function WP_SEO_MCP\get_settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Guard {

	public const MODE_READ_ONLY = 'read_only';
	public const MODE_STAGING   = 'staging';
	public const MODE_LIVE_SAFE = 'live_safe';

	public const RISK_LOW    = 'low';
	public const RISK_MEDIUM = 'medium';
	public const RISK_HIGH   = 'high';

	private ?Auth $auth;
	private ?Policy_Engine $policy_engine = null;

	public function __construct( ?Auth $auth = null, ?object $policy_or_legacy = null ) {
		$this->auth          = $auth;
		$this->policy_engine = ( $policy_or_legacy instanceof Policy_Engine ) ? $policy_or_legacy : null;
	}

	public function set_policy_engine( ?Policy_Engine $policy_engine ): void {
		$this->policy_engine = $policy_engine;
	}

	public function get_policy_engine(): Policy_Engine {
		if ( null === $this->policy_engine ) {
			$this->policy_engine = new Policy_Engine();
		}
		return $this->policy_engine;
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array{allowed: bool, force_staging: bool, rule_code: string, reason: string}
	 */
	public function evaluate_policy( string $operation, int $post_id = 0, array $context = [] ): array {
		return $this->get_policy_engine()->evaluate( $operation, $post_id, $context );
	}

	public function set_auth( ?Auth $auth ): void {
		$this->auth = $auth;
	}

	public function is_token_authenticated(): bool {
		return null !== $this->auth && $this->auth->has_authenticated_client();
	}

	/**
	 * بررسی داشتن اسکوپ مشخص در توکن احرازشده یا سطح دسترسی وردپرس در فراخوانی بدون توکن.
	 *
	 * @return bool|WP_Error
	 */
	public function require_scope( string $scope ) {
		if ( $this->is_token_authenticated() ) {
			if ( ! $this->auth->current_token_has_scope( $scope ) ) {
				return new WP_Error(
					'mcp_insufficient_scope',
					sprintf( 'Token lacks required scope: %s.', $scope ),
					[ 'status' => 403 ]
				);
			}

			if ( 'technical_admin' === $scope && function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Bound user lacks Administrator (manage_options) capability required for technical_admin operations.',
					[ 'status' => 403 ]
				);
			}

			return true;
		}

		if ( 'technical_admin' === $scope ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Administrator (manage_options) capability is required for this operation.',
					[ 'status' => 403 ]
				);
			}

			return true;
		}

		if ( in_array( $scope, [ 'meta_write', 'content_write' ], true ) ) {
			if ( ! ( current_user_can( 'edit_others_posts' ) || current_user_can( 'manage_options' ) ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Editor (edit_others_posts) or Administrator capability is required for write operations.',
					[ 'status' => 403 ]
				);
			}

			return true;
		}

		if ( 'read_only' === $scope ) {
			if ( ! ( current_user_can( 'edit_others_posts' ) || current_user_can( 'manage_options' ) ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Insufficient WordPress capability to access MCP tools.',
					[ 'status' => 403 ]
				);
			}

			return true;
		}

		return new WP_Error(
			'mcp_capability_denied',
			'Insufficient WordPress capability to access MCP tools.',
			[ 'status' => 403 ]
		);
	}

	public function get_execution_mode(): string {
		$settings = get_settings();
		$mode     = (string) ( $settings['execution_mode'] ?? self::MODE_READ_ONLY );
		$allowed  = [ self::MODE_READ_ONLY, self::MODE_STAGING, self::MODE_LIVE_SAFE ];

		return in_array( $mode, $allowed, true ) ? $mode : self::MODE_READ_ONLY;
	}

	public function is_write_allowed(): bool {
		return self::MODE_READ_ONLY !== $this->get_execution_mode();
	}

	public function should_stage_changes( string $risk = self::RISK_MEDIUM, int $post_id = 0 ): bool {
		if ( self::RISK_HIGH === $risk ) {
			return true;
		}

		if ( $post_id > 0 ) {
			$policy_eval = $this->evaluate_policy( 'write', $post_id );
			if ( ! empty( $policy_eval['force_staging'] ) ) {
				return true;
			}
		}

		return self::MODE_STAGING === $this->get_execution_mode();
	}

	public function is_same_site_url( string $url ): bool {
		$parsed = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}

		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}

		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $site_host ) {
			return false;
		}

		return strtolower( (string) $parsed['host'] ) === $site_host;
	}

	public function is_post_locked( int $post_id ): bool {
		$lock = get_post_meta( $post_id, '_edit_lock', true );
		if ( ! is_string( $lock ) || '' === trim( $lock ) || false === strpos( $lock, ':' ) ) {
			return false;
		}

		$parts = explode( ':', $lock, 2 );
		$time  = (int) $parts[0];
		$user  = (int) $parts[1];

		if ( $time <= 0 || $user <= 0 ) {
			return false;
		}

		if ( ( time() - $time ) >= 150 ) {
			return false;
		}

		if ( $this->is_token_authenticated() ) {
			return true;
		}

		return get_current_user_id() !== $user;
	}

	public function get_allowed_post_types(): array {
		$settings = get_settings();
		$types    = $settings['allowed_post_types'] ?? [ 'post', 'page' ];

		return is_array( $types ) ? array_values( array_filter( array_map( 'sanitize_key', $types ) ) ) : [ 'post', 'page' ];
	}

	/**
	 * بررسی مجوز دسترسی به یک پست خاص برای خواندن یا نوشتن.
	 *
	 * @return WP_Post|WP_Error
	 */
	public function validate_post_access( int $post_id, bool $for_write = false ) {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'mcp_post_not_found', 'Post not found.' );
		}

		$allowed_types = $this->get_allowed_post_types();
		if ( 'attachment' !== $post->post_type && ! in_array( $post->post_type, $allowed_types, true ) ) {
			return new WP_Error(
				'mcp_post_type_forbidden',
				sprintf( 'Post type "%s" is not allowed by MCP settings.', $post->post_type )
			);
		}

		if ( ! empty( $post->post_password ) ) {
			return new WP_Error( 'mcp_post_protected', 'Password-protected posts cannot be accessed via MCP.' );
		}

		$settings             = get_settings();
		$is_non_public_status = 'attachment' !== $post->post_type && 'publish' !== $post->post_status;
		if ( $is_non_public_status ) {
			if ( empty( $settings['allow_private_posts'] ) ) {
				return new WP_Error( 'mcp_private_post_forbidden', 'Private or unpublished posts are restricted by MCP settings.' );
			}
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Bound user does not have permission to access this private or unpublished post.'
				);
			}
		}

		if ( $for_write ) {
			if ( ! $this->is_write_allowed() ) {
				return new WP_Error(
					'mcp_read_only_mode',
					'Server is in read_only mode. Write operations are blocked.'
				);
			}

			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				return new WP_Error(
					'mcp_capability_denied',
					'Bound user does not have permission to edit this post.'
				);
			}

			$policy_eval = $this->evaluate_policy( 'write', $post->ID );
			if ( ! $policy_eval['allowed'] ) {
				return new WP_Error(
					$policy_eval['rule_code'],
					$policy_eval['reason'],
					[ 'status' => 403 ]
				);
			}
		}

		return $post;
	}

	public function is_page_builder_post( int $post_id ): bool {
		if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return true;
		}
		if ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
			return true;
		}
		if ( ! empty( get_post_meta( $post_id, '_fl_builder_enabled', true ) ) ) {
			return true;
		}
		if ( ! empty( get_post_meta( $post_id, '_bricks_page_content_2', true ) ) ) {
			return true;
		}
		if ( ! empty( get_post_meta( $post_id, 'ct_builder_shortcodes', true ) ) ) {
			return true;
		}

		$content = (string) get_post_field( 'post_content', $post_id );
		if ( false !== strpos( $content, '[vc_row' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * @return bool|WP_Error
	 */
	public function assert_content_editable( int $post_id ) {
		$settings = get_settings();

		if ( ! empty( $settings['protect_page_builders'] ) && $this->is_page_builder_post( $post_id ) ) {
			return new WP_Error(
				'mcp_page_builder_locked',
				'Direct post_content edits are locked on page-builder pages. Only SEO metadata and media alt texts can be modified.'
			);
		}

		return true;
	}

	public function sanitize_seo_text( string $value, int $max_length = 255 ): string {
		$clean = sanitize_text_field( $value );
		$clean = trim( preg_replace( '/\s+/u', ' ', $clean ) ?? $clean );

		return Path_Normalizer::utf8_substr( $clean, $max_length );
	}
}
