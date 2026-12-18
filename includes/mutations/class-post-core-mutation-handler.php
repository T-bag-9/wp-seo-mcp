<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Post_Core_Mutation_Handler implements Mutation_Handler_Interface {

	public function supports( string $field_key ): bool {
		return 'post_core:fields' === $field_key;
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return hash( 'sha256', 'post_core_missing:' . $post_id );
		}

		$payload = json_decode( $new_value_raw, true );
		$snap    = [];
		if ( is_array( $payload ) && ( array_key_exists( 'post_title', $payload ) || array_key_exists( 'post_excerpt', $payload ) ) ) {
			if ( array_key_exists( 'post_title', $payload ) ) {
				$snap['post_title'] = (string) $post->post_title;
			}
			if ( array_key_exists( 'post_excerpt', $payload ) ) {
				$snap['post_excerpt'] = (string) $post->post_excerpt;
			}
		} else {
			$snap = [
				'post_title'   => (string) $post->post_title,
				'post_excerpt' => (string) $post->post_excerpt,
			];
		}

		return hash( 'sha256', 'post_core:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'mcp_post_not_found', 'Post not found.' );
		}

		$payload = json_decode( $new_value, true );
		if ( ! is_array( $payload ) || ( ! array_key_exists( 'post_title', $payload ) && ! array_key_exists( 'post_excerpt', $payload ) ) ) {
			return new WP_Error( 'mcp_invalid_post_core_payload', 'Invalid staged post_core:fields payload.' );
		}

		$live_old   = [];
		$update_arr = [ 'ID' => $post->ID ];

		if ( array_key_exists( 'post_title', $payload ) ) {
			$clean_title = sanitize_text_field( wp_strip_all_tags( (string) $payload['post_title'] ) );
			if ( '' === trim( $clean_title ) ) {
				return new WP_Error( 'mcp_empty_post_title', 'post_title cannot be empty.' );
			}
			$live_old['post_title']   = (string) $post->post_title;
			$update_arr['post_title'] = wp_slash( $clean_title );
		}

		if ( array_key_exists( 'post_excerpt', $payload ) ) {
			$clean_excerpt              = sanitize_textarea_field( wp_strip_all_tags( (string) $payload['post_excerpt'] ) );
			$live_old['post_excerpt']   = (string) $post->post_excerpt;
			$update_arr['post_excerpt'] = wp_slash( $clean_excerpt );
		}

		$this->save_revision( $post->ID );

		$res = wp_update_post( $update_arr, true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 0 === (int) $res ) {
			return new WP_Error( 'mcp_update_post_failed', 'Failed to update post_title / post_excerpt.' );
		}

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post->ID );
		}

		return (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		$logged_new  = json_decode( $new_value, true );
		$old_payload = json_decode( $old_value, true );

		if ( ! $force && is_array( $logged_new ) ) {
			if ( ! $this->state_matches( $post, $logged_new ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live post_title or post_excerpt differs from logged applied state (manual edit detected). Pass force=true or review before reverting.'
				);
			}
		}

		if ( ! is_array( $old_payload ) || ( ! array_key_exists( 'post_title', $old_payload ) && ! array_key_exists( 'post_excerpt', $old_payload ) ) ) {
			return false;
		}

		$update_arr = [ 'ID' => $post->ID ];
		if ( array_key_exists( 'post_title', $old_payload ) ) {
			$clean_title = sanitize_text_field( wp_strip_all_tags( (string) $old_payload['post_title'] ) );
			if ( '' === trim( $clean_title ) ) {
				return new WP_Error( 'mcp_empty_post_title', 'Cannot rollback to an empty post_title.' );
			}
			$update_arr['post_title'] = wp_slash( $clean_title );
		}
		if ( array_key_exists( 'post_excerpt', $old_payload ) ) {
			$update_arr['post_excerpt'] = wp_slash( sanitize_textarea_field( wp_strip_all_tags( (string) $old_payload['post_excerpt'] ) ) );
		}

		$this->save_revision( $post->ID );

		$res = wp_update_post( $update_arr, true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 0 === (int) $res ) {
			return false;
		}

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post->ID );
		}

		return true;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		$expected = json_decode( $expected_new_value, true );
		$post     = get_post( $post_id );

		if ( ! is_array( $expected ) || ! $post instanceof WP_Post ) {
			return [
				'verified'  => false,
				'status'    => 'mismatch',
				'field_key' => $field_key,
			];
		}

		$matched = $this->state_matches( $post, $expected );

		return [
			'verified'  => $matched,
			'status'    => $matched ? 'verified' : 'mismatch',
			'field_key' => $field_key,
		];
	}

	/**
	 * @param array<string, mixed> $expected
	 */
	private function state_matches( WP_Post $post, array $expected ): bool {
		if ( array_key_exists( 'post_title', $expected ) && (string) $post->post_title !== (string) $expected['post_title'] ) {
			return false;
		}
		if ( array_key_exists( 'post_excerpt', $expected ) && (string) $post->post_excerpt !== (string) $expected['post_excerpt'] ) {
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
