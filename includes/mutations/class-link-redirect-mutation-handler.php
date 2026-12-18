<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Internal_Link_Engine;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Link_Redirect_Mutation_Handler implements Mutation_Handler_Interface {

	private Redirect_Adapter_Interface $redirect_adapter;
	private SEO_Adapter_Interface $adapter;
	private ?Auth $auth;

	public function __construct(
		Redirect_Adapter_Interface $redirect_adapter,
		SEO_Adapter_Interface $adapter,
		?Auth $auth = null
	) {
		$this->redirect_adapter = $redirect_adapter;
		$this->adapter          = $adapter;
		$this->auth             = $auth;
	}

	public function supports( string $field_key ): bool {
		return in_array( $field_key, [ 'link:insert', 'redirect:create', 'internal_link:rewrite' ], true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		if ( 'redirect:create' === $field_key ) {
			return [
				'cap'       => 'manage_options',
				'object_id' => null,
			];
		}

		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$payload = json_decode( $new_value_raw, true );

		if ( 'redirect:create' === $field_key ) {
			$source_uri = is_array( $payload ) ? '/' . ltrim( (string) ( $payload['source_uri'] ?? '' ), '/' ) : '';
			return hash( 'sha256', 'redirect:' . $source_uri . ':' . ( $this->redirect_adapter->redirect_exists( $source_uri ) ? '1' : '0' ) );
		}

		if ( 'internal_link:rewrite' === $field_key ) {
			$surface = is_array( $payload ) ? (string) ( $payload['surface'] ?? 'post_content' ) : 'post_content';
			$live    = $this->read_rewrite_surface( $post_id, $surface );
			return hash( 'sha256', 'internal_link_rewrite:' . $surface . ':' . ( null === $live ? 'missing' : $live ) );
		}

		// link:insert
		$location_type = is_array( $payload ) ? (string) ( $payload['location_type'] ?? '' ) : '';
		$location_id   = is_array( $payload ) ? (string) ( $payload['location_id'] ?? '' ) : '';
		$live_html     = ( '' !== $location_type && '' !== $location_id )
			? Internal_Link_Engine::read_container_html( $post_id, $location_type, $location_id )
			: null;
		return hash( 'sha256', 'link_insert:' . ( null === $live_html ? 'missing' : $live_html ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$payload = json_decode( $new_value, true );

		if ( 'redirect:create' === $field_key ) {
			if ( ! is_array( $payload ) ) {
				return new WP_Error( 'mcp_invalid_redirect_payload', 'Invalid staged redirect payload.' );
			}
			$redirection_id = $this->redirect_adapter->insert_redirect( $payload );
			if ( is_wp_error( $redirection_id ) ) {
				return $redirection_id;
			}
			return (string) $redirection_id;
		}

		if ( 'internal_link:rewrite' === $field_key ) {
			return $this->apply_internal_link_rewrite( $post_id, $new_value, $payload );
		}

		// link:insert
		$location_type = is_array( $payload ) ? (string) ( $payload['location_type'] ?? '' ) : '';
		$location_id   = is_array( $payload ) ? (string) ( $payload['location_id'] ?? '' ) : '';
		$new_html      = is_array( $payload ) ? (string) ( $payload['new_html'] ?? '' ) : '';
		if ( '' === $location_type || '' === $location_id || '' === $new_html ) {
			return new WP_Error( 'mcp_invalid_link_payload', 'Invalid staged link:insert payload.' );
		}

		$live_html = Internal_Link_Engine::read_container_html( $post_id, $location_type, $location_id );
		if ( null === $live_html ) {
			return new WP_Error( 'mcp_container_not_found', 'Target container for link insertion was not found.' );
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		$written = Internal_Link_Engine::write_container_html( $post_id, $location_type, $location_id, $new_html );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		$this->reindex_post_if_possible( $post_id );

		return (string) wp_json_encode(
			[
				'location_type' => $location_type,
				'location_id'   => $location_id,
				'target_url'    => (string) ( $payload['target_url'] ?? '' ),
				'anchor_text'   => (string) ( $payload['anchor_text'] ?? '' ),
				'old_html'      => $live_html,
			],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( 'redirect:create' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			$source_uri = is_array( $logged_new ) ? '/' . ltrim( (string) ( $logged_new['source_uri'] ?? '' ), '/' ) : '';
			if ( ! $force && '' !== $source_uri && ! $this->redirect_adapter->redirect_exists( $source_uri ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Target redirect rule is no longer active (manual edit or deletion detected). Pass force=true or review before reverting.'
				);
			}

			return $this->redirect_adapter->rollback_redirect( $old_value );
		}

		if ( 'internal_link:rewrite' === $field_key ) {
			return $this->rollback_internal_link_rewrite( $post_id, $old_value, $new_value, $force );
		}

		// link:insert
		$new_payload   = json_decode( $new_value, true );
		$old_payload   = json_decode( $old_value, true );
		$location_type = is_array( $old_payload ) ? (string) ( $old_payload['location_type'] ?? '' ) : '';
		$location_id   = is_array( $old_payload ) ? (string) ( $old_payload['location_id'] ?? '' ) : '';
		$old_html      = is_array( $old_payload ) ? (string) ( $old_payload['old_html'] ?? '' ) : '';

		if ( ! $force && is_array( $new_payload ) && '' !== $location_type && '' !== $location_id ) {
			$live_html = Internal_Link_Engine::read_container_html( $post_id, $location_type, $location_id );
			if ( null === $live_html || trim( $live_html ) !== trim( (string) ( $new_payload['new_html'] ?? '' ) ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live container HTML differs from logged applied state. Pass force=true or review before reverting.'
				);
			}
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		$res = ( '' !== $location_type && '' !== $location_id )
			? Internal_Link_Engine::write_container_html( $post_id, $location_type, $location_id, $old_html )
			: false;
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$ok = (bool) $res;
		if ( $ok ) {
			$this->reindex_post_if_possible( $post_id );
		}

		return $ok;
	}

	/**
	 * Read-after-write verification for internal_link:rewrite mutations.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		if ( 'internal_link:rewrite' !== $field_key ) {
			return [
				'verified'  => true,
				'status'    => 'unverifiable',
				'field_key' => $field_key,
			];
		}

		$decoded     = json_decode( $expected_new_value, true );
		$surface     = is_array( $decoded ) && isset( $decoded['surface'] ) ? (string) $decoded['surface'] : 'post_content';
		$expected    = is_array( $decoded ) && array_key_exists( 'new_content', $decoded ) ? (string) $decoded['new_content'] : $expected_new_value;
		$live        = $this->read_rewrite_surface( $post_id, $surface );
		$matches     = null !== $live && hash_equals( hash( 'sha256', $expected ), hash( 'sha256', $live ) );

		return [
			'verified'  => $matches,
			'status'    => $matches ? 'verified' : 'mismatch',
			'field_key' => $field_key,
			'surface'   => $surface,
		];
	}

	/**
	 * @param mixed $payload
	 * @return string|WP_Error
	 */
	private function apply_internal_link_rewrite( int $post_id, string $raw_new_value, $payload ) {
		if ( $post_id <= 0 ) {
			return new WP_Error( 'mcp_invalid_post_id', 'Valid post_id is required for internal_link:rewrite.' );
		}

		$surface     = is_array( $payload ) && isset( $payload['surface'] ) ? sanitize_key( (string) $payload['surface'] ) : 'post_content';
		$new_content = is_array( $payload ) && array_key_exists( 'new_content', $payload )
			? (string) $payload['new_content']
			: $raw_new_value;

		if ( ! in_array( $surface, [ 'post_content', 'elementor_data' ], true ) || '' === $new_content ) {
			return new WP_Error( 'mcp_invalid_rewrite_payload', 'Invalid staged internal_link:rewrite payload.' );
		}

		$live_old = $this->read_rewrite_surface( $post_id, $surface );
		if ( null === $live_old ) {
			return new WP_Error( 'mcp_rewrite_surface_missing', sprintf( 'Target surface "%s" not found on post %d.', $surface, $post_id ) );
		}

		if ( 'elementor_data' === $surface ) {
			$decoded_check = json_decode( $new_content, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded_check ) ) {
				return new WP_Error( 'mcp_invalid_elementor_json', 'Staged Elementor rewrite payload is not valid JSON.' );
			}
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		$written = $this->write_rewrite_surface( $post_id, $surface, $new_content );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		$this->reindex_post_if_possible( $post_id );

		return (string) wp_json_encode(
			[
				'surface'     => $surface,
				'old_content' => $live_old,
				'repairs'     => is_array( $payload ) && is_array( $payload['repairs'] ?? null ) ? $payload['repairs'] : [],
			],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * @return bool|WP_Error
	 */
	private function rollback_internal_link_rewrite( int $post_id, string $old_value, string $new_value, bool $force ) {
		$old_payload = json_decode( $old_value, true );
		$new_payload = json_decode( $new_value, true );

		$surface = is_array( $old_payload ) && isset( $old_payload['surface'] )
			? sanitize_key( (string) $old_payload['surface'] )
			: ( is_array( $new_payload ) && isset( $new_payload['surface'] ) ? sanitize_key( (string) $new_payload['surface'] ) : 'post_content' );

		$restore_content = is_array( $old_payload ) && array_key_exists( 'old_content', $old_payload )
			? (string) $old_payload['old_content']
			: $old_value;

		$expected_live = is_array( $new_payload ) && array_key_exists( 'new_content', $new_payload )
			? (string) $new_payload['new_content']
			: $new_value;

		if ( ! $force ) {
			$live = $this->read_rewrite_surface( $post_id, $surface );
			if ( null === $live || trim( $live ) !== trim( $expected_live ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live content differs from logged internal_link:rewrite state. Pass force=true or review before reverting.'
				);
			}
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		$written = $this->write_rewrite_surface( $post_id, $surface, $restore_content );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		$this->reindex_post_if_possible( $post_id );
		return true;
	}

	private function read_rewrite_surface( int $post_id, string $surface ): ?string {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		if ( 'elementor_data' === $surface ) {
			$raw = (string) get_post_meta( $post_id, '_elementor_data', true );
			return '' !== trim( $raw ) ? $raw : null;
		}
		return (string) $post->post_content;
	}

	/**
	 * @return bool|WP_Error
	 */
	private function write_rewrite_surface( int $post_id, string $surface, string $content ) {
		if ( 'elementor_data' === $surface ) {
			$saved = update_post_meta( $post_id, '_elementor_data', wp_slash( $content ) );
			if ( false === $saved ) {
				$current = (string) get_post_meta( $post_id, '_elementor_data', true );
				if ( $current !== $content ) {
					return new WP_Error( 'mcp_elementor_save_failed', 'Failed to save rewritten _elementor_data.' );
				}
			}
			if ( class_exists( Elementor_DOM_Helper::class ) ) {
				Elementor_DOM_Helper::clear_page_cache( $post_id );
			}
			clean_post_cache( $post_id );
			return true;
		}

		$safe_html = current_user_can( 'unfiltered_html' ) ? $content : wp_kses_post( $content );
		$res       = wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => wp_slash( $safe_html ),
			],
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		clean_post_cache( $post_id );
		return true;
	}

	private function reindex_post_if_possible( int $post_id ): void {
		if ( ! class_exists( Content_Indexer::class ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		$guard   = new Guard( $this->auth );
		$indexer = new Content_Indexer( $guard, $this->adapter );
		$indexer->index_post( $post, true );
	}
}
