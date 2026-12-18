<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Integrations\Classic_HTML_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Classic_HTML_Mutation_Handler implements Mutation_Handler_Interface {

	private const SUPPORTED_KEYS = [
		'classic_html:node',
		'classic_html:batch',
	];

	public function supports( string $field_key ): bool {
		return in_array( $field_key, self::SUPPORTED_KEYS, true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$payload = json_decode( $new_value_raw, true );

		if ( 'classic_html:node' === $field_key ) {
			$node_path = is_array( $payload ) ? (string) ( $payload['node_path'] ?? '' ) : '';
			$live      = '' !== $node_path ? Classic_HTML_Service::read_node_state( $post_id, $node_path ) : null;
			if ( null === $live ) {
				return hash( 'sha256', 'classic_html_node_missing:' . $post_id . ':' . $node_path );
			}
			$snap = [
				'node_path' => $live['node_path'],
				'tag'       => $live['tag'],
				'node_hash' => $live['node_hash'],
			];
			return hash( 'sha256', 'classic_html_node:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		// classic_html:batch
		$items = is_array( $payload ) && isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : [];
		$snap  = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['node_path'] ) ) {
				continue;
			}
			$path = (string) $item['node_path'];
			$live = Classic_HTML_Service::read_node_state( $post_id, $path );
			if ( null === $live ) {
				$snap[ $path ] = '__missing__';
				continue;
			}
			$snap[ $path ] = [
				'node_path' => $live['node_path'],
				'tag'       => $live['tag'],
				'node_hash' => $live['node_hash'],
			];
		}
		ksort( $snap );
		return hash( 'sha256', 'classic_html_batch:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$payload = json_decode( $new_value, true );

		if ( 'classic_html:node' === $field_key ) {
			if ( ! is_array( $payload ) || empty( $payload['node_path'] ) ) {
				return new WP_Error( 'mcp_invalid_classic_html_payload', 'Invalid staged Classic HTML node payload.' );
			}

			$node_path = (string) $payload['node_path'];
			$live      = Classic_HTML_Service::read_node_state( $post_id, $node_path );
			if ( null === $live ) {
				return new WP_Error( 'mcp_node_not_found', sprintf( 'Classic HTML node "%s" was not found.', $node_path ) );
			}

			$live_old = $this->extract_old_record( $live, $payload );
			$this->save_revision( $post_id );

			$applied = Classic_HTML_Service::apply_updates( $post_id, [ $payload ] );
			if ( is_wp_error( $applied ) ) {
				return $applied;
			}

			return (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		// classic_html:batch
		$items = is_array( $payload ) && isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : [];
		if ( empty( $items ) ) {
			return new WP_Error( 'mcp_invalid_classic_html_payload', 'Invalid staged Classic HTML batch payload.' );
		}

		$live_old_items = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['node_path'] ) ) {
				return new WP_Error( 'mcp_invalid_classic_html_payload', 'Invalid item inside Classic HTML batch payload.' );
			}
			$path = (string) $item['node_path'];
			$live = Classic_HTML_Service::read_node_state( $post_id, $path );
			if ( null === $live ) {
				return new WP_Error( 'mcp_node_not_found', sprintf( 'Classic HTML node "%s" was not found.', $path ) );
			}
			$live_old_items[] = $this->extract_old_record( $live, $item );
		}

		$this->save_revision( $post_id );

		$applied = Classic_HTML_Service::apply_updates( $post_id, $items );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		return (string) wp_json_encode( [ 'items' => $live_old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$logged_new  = json_decode( $new_value, true );
		$old_payload = json_decode( $old_value, true );

		if ( 'classic_html:node' === $field_key ) {
			if ( ! $force && is_array( $logged_new ) && ! empty( $logged_new['node_path'] ) ) {
				$live = Classic_HTML_Service::read_node_state( $post_id, (string) $logged_new['node_path'] );
				if ( null === $live || ! $this->node_state_matches( $live, $logged_new ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live Classic HTML node differs from logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}

			if ( ! is_array( $old_payload ) || empty( $old_payload['node_path'] ) ) {
				return false;
			}

			$this->save_revision( $post_id );
			$res = Classic_HTML_Service::apply_updates( $post_id, [ $old_payload ], true );
			return is_wp_error( $res ) ? $res : true;
		}

		// classic_html:batch
		$new_items = is_array( $logged_new ) && isset( $logged_new['items'] ) && is_array( $logged_new['items'] ) ? $logged_new['items'] : [];
		$old_items = is_array( $old_payload ) && isset( $old_payload['items'] ) && is_array( $old_payload['items'] ) ? $old_payload['items'] : [];

		if ( ! $force && ! empty( $new_items ) ) {
			foreach ( $new_items as $item ) {
				if ( ! is_array( $item ) || empty( $item['node_path'] ) ) {
					continue;
				}
				$path = (string) $item['node_path'];
				$live = Classic_HTML_Service::read_node_state( $post_id, $path );
				if ( null === $live || ! $this->node_state_matches( $live, $item ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						sprintf(
							'Current live Classic HTML node "%s" differs from logged applied batch state (manual edit detected). Pass force=true or review before reverting.',
							$path
						)
					);
				}
			}
		}

		if ( empty( $old_items ) ) {
			return false;
		}

		$this->save_revision( $post_id );
		$res = Classic_HTML_Service::apply_updates( $post_id, $old_items, true );
		return is_wp_error( $res ) ? $res : true;
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write) روی گره‌های Classic HTML.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		$expected = json_decode( $expected_new_value, true );
		if ( ! is_array( $expected ) ) {
			return [
				'verified'  => false,
				'status'    => 'mismatch',
				'field_key' => $field_key,
			];
		}

		if ( 'classic_html:node' === $field_key ) {
			$path    = (string) ( $expected['node_path'] ?? '' );
			$live    = '' !== $path ? Classic_HTML_Service::read_node_state( $post_id, $path ) : null;
			$matched = null !== $live && $this->node_state_matches( $live, $expected );

			return [
				'verified'  => $matched,
				'status'    => $matched ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		// classic_html:batch
		$items = isset( $expected['items'] ) && is_array( $expected['items'] ) ? $expected['items'] : [];
		if ( empty( $items ) ) {
			return [
				'verified'  => false,
				'status'    => 'mismatch',
				'field_key' => $field_key,
			];
		}

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['node_path'] ) ) {
				continue;
			}
			$path = (string) $item['node_path'];
			$live = Classic_HTML_Service::read_node_state( $post_id, $path );
			if ( null === $live || ! $this->node_state_matches( $live, $item ) ) {
				return [
					'verified'         => false,
					'status'           => 'mismatch',
					'field_key'        => $field_key,
					'failed_node_path' => $path,
				];
			}
		}

		return [
			'verified'       => true,
			'status'         => 'verified',
			'field_key'      => $field_key,
			'verified_count' => count( $items ),
		];
	}

	/**
	 * @param array<string, mixed> $live
	 * @param array<string, mixed> $target
	 * @return array<string, mixed>
	 */
	private function extract_old_record( array $live, array $target ): array {
		$old = [
			'node_path' => (string) $live['node_path'],
			'tag'       => (string) $live['tag'],
		];
		if ( array_key_exists( 'text', $target ) ) {
			$old['text'] = (string) ( $live['html'] ?? '' );
		}
		if ( array_key_exists( 'href', $target ) ) {
			$old['href'] = (string) ( $live['href'] ?? '' );
		}
		if ( array_key_exists( 'is_external', $target ) ) {
			$old['is_external'] = (bool) ( $live['is_external'] ?? false );
			$old['rel']         = (string) ( $live['rel'] ?? '' );
		}
		if ( array_key_exists( 'nofollow', $target ) ) {
			$old['nofollow'] = (bool) ( $live['nofollow'] ?? false );
			if ( ! array_key_exists( 'rel', $old ) ) {
				$old['rel'] = (string) ( $live['rel'] ?? '' );
			}
		}
		return $old;
	}

	/**
	 * @param array<string, mixed> $live
	 * @param array<string, mixed> $expected
	 */
	private function node_state_matches( array $live, array $expected ): bool {
		if ( array_key_exists( 'text', $expected ) && (string) ( $live['html'] ?? '' ) !== (string) $expected['text'] ) {
			return false;
		}
		if ( array_key_exists( 'href', $expected ) && (string) ( $live['href'] ?? '' ) !== (string) $expected['href'] ) {
			return false;
		}
		if ( array_key_exists( 'is_external', $expected ) && (bool) ( $live['is_external'] ?? false ) !== (bool) $expected['is_external'] ) {
			return false;
		}
		if ( array_key_exists( 'nofollow', $expected ) && (bool) ( $live['nofollow'] ?? false ) !== (bool) $expected['nofollow'] ) {
			return false;
		}
		return true;
	}

	private function save_revision( int $post_id ): void {
		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}
	}
}
