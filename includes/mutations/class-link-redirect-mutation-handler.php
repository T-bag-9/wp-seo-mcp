<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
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
		return in_array( $field_key, [ 'link:insert', 'redirect:create' ], true );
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
