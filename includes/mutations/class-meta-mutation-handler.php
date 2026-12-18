<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Meta_Mutation_Handler implements Mutation_Handler_Interface {

	private SEO_Adapter_Interface $adapter;

	public function __construct( SEO_Adapter_Interface $adapter ) {
		$this->adapter = $adapter;
	}

	public function supports( string $field_key ): bool {
		return 'media:alt' === $field_key || 'media:fields' === $field_key || 0 === strpos( $field_key, 'seo:' );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		if ( 'media:fields' === $field_key ) {
			$decoded = json_decode( $new_value_raw, true );
			$keys    = is_array( $decoded ) && ! empty( $decoded )
				? array_keys( $decoded )
				: [ 'alt_text', 'title', 'caption', 'description' ];
			$live    = $this->read_media_fields( $post_id, $keys );
			return hash( 'sha256', 'field:media:fields:' . (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		return hash( 'sha256', 'field:' . $field_key . ':' . $this->read_field_value( $post_id, $field_key ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		if ( 'media:fields' === $field_key ) {
			$fields = json_decode( $new_value, true );
			if ( ! is_array( $fields ) || empty( $fields ) ) {
				return new WP_Error( 'mcp_invalid_media_payload', 'Invalid media:fields payload.' );
			}
			$latest_old = $this->read_media_fields( $post_id, array_keys( $fields ) );
			if ( ! $this->write_media_fields( $post_id, $fields ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to write media fields to database.' );
			}
			return (string) wp_json_encode( $latest_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		$latest_old = $this->read_field_value( $post_id, $field_key );
		if ( ! $this->write_field_value( $post_id, $field_key, $new_value ) ) {
			return new WP_Error( 'mcp_apply_failed', 'Failed to write field value to database.' );
		}

		return $latest_old;
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( 'media:fields' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			$old_fields = json_decode( $old_value, true );
			if ( ! $force && is_array( $logged_new ) && ! empty( $logged_new ) ) {
				$live = $this->read_media_fields( $post_id, array_keys( $logged_new ) );
				foreach ( $logged_new as $k => $expected ) {
					if ( ( $live[ $k ] ?? null ) !== $expected ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							'Current live media fields differ from logged applied state. Pass force=true or review before reverting.'
						);
					}
				}
			}
			if ( ! is_array( $old_fields ) || empty( $old_fields ) ) {
				return false;
			}
			return $this->write_media_fields( $post_id, $old_fields );
		}

		if ( ! $force ) {
			$live_val = $this->read_field_value( $post_id, $field_key );
			if ( $live_val !== $new_value ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
				);
			}
		}

		return $this->write_field_value( $post_id, $field_key, $old_value );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write): خوانش مجدد از دیتابیس/آداپتور و تطبیق با مقدار نوشته‌شده.
	 *
	 * @return array{verified: bool, status: string, field_key: string, expected?: string, actual?: string}
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		if ( 'media:fields' === $field_key ) {
			$expected = json_decode( $expected_new_value, true );
			if ( ! is_array( $expected ) || empty( $expected ) ) {
				return [
					'verified'  => false,
					'status'    => 'mismatch',
					'field_key' => $field_key,
				];
			}
			$actual = $this->read_media_fields( $post_id, array_keys( $expected ) );
			foreach ( $expected as $k => $val ) {
				if ( ( $actual[ $k ] ?? null ) !== $val ) {
					return [
						'verified'  => false,
						'status'    => 'mismatch',
						'field_key' => $field_key,
						'expected'  => $expected_new_value,
						'actual'    => (string) wp_json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					];
				}
			}
			return [
				'verified'  => true,
				'status'    => 'verified',
				'field_key' => $field_key,
			];
		}

		$actual = $this->read_field_value( $post_id, $field_key );
		if ( $actual === $expected_new_value ) {
			return [
				'verified'  => true,
				'status'    => 'verified',
				'field_key' => $field_key,
			];
		}

		return [
			'verified'  => false,
			'status'    => 'mismatch',
			'field_key' => $field_key,
			'expected'  => $expected_new_value,
			'actual'    => $actual,
		];
	}

	private function read_field_value( int $post_id, string $field_key ): string {
		if ( 'media:alt' === $field_key ) {
			return (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
		}

		if ( 0 === strpos( $field_key, 'seo:' ) ) {
			$seo_field = substr( $field_key, 4 );
			return $this->adapter->get_field( $post_id, $seo_field );
		}

		return '';
	}

	private function write_field_value( int $post_id, string $field_key, string $value ): bool {
		if ( 'media:alt' === $field_key ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, '_wp_attachment_image_alt' );
				return true;
			}
			$current = (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
			return $current === $value ? true : false !== update_post_meta( $post_id, '_wp_attachment_image_alt', wp_slash( $value ) );
		}

		if ( 0 === strpos( $field_key, 'seo:' ) ) {
			$seo_field = substr( $field_key, 4 );
			return $this->adapter->update_field( $post_id, $seo_field, $value );
		}

		return false;
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<string, string>
	 */
	private function read_media_fields( int $post_id, array $keys ): array {
		$post = get_post( $post_id );
		$out  = [];
		foreach ( $keys as $k ) {
			if ( 'alt_text' === $k ) {
				$out['alt_text'] = (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
			} elseif ( 'title' === $k ) {
				$out['title'] = $post ? (string) $post->post_title : '';
			} elseif ( 'caption' === $k ) {
				$out['caption'] = $post ? (string) $post->post_excerpt : '';
			} elseif ( 'description' === $k ) {
				$out['description'] = $post ? (string) $post->post_content : '';
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function write_media_fields( int $post_id, array $fields ): bool {
		if ( array_key_exists( 'alt_text', $fields ) ) {
			$alt = (string) $fields['alt_text'];
			if ( ! $this->write_field_value( $post_id, 'media:alt', $alt ) ) {
				return false;
			}
		}

		$post_update = [ 'ID' => $post_id ];
		$has_post    = false;
		if ( array_key_exists( 'title', $fields ) ) {
			$post_update['post_title'] = (string) $fields['title'];
			$has_post                  = true;
		}
		if ( array_key_exists( 'caption', $fields ) ) {
			$post_update['post_excerpt'] = (string) $fields['caption'];
			$has_post                    = true;
		}
		if ( array_key_exists( 'description', $fields ) ) {
			$post_update['post_content'] = (string) $fields['description'];
			$has_post                    = true;
		}

		if ( $has_post ) {
			$res = wp_update_post( $post_update, true );
			if ( is_wp_error( $res ) || 0 === $res ) {
				return false;
			}
		}

		clean_post_cache( $post_id );
		return true;
	}
}
