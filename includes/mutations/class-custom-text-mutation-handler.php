<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Tools\Tool_Site_Meta_Text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Custom_Text_Mutation_Handler implements Mutation_Handler_Interface {

	private ?SEO_Adapter_Interface $adapter;

	public function __construct( ?SEO_Adapter_Interface $adapter = null ) {
		$this->adapter = $adapter;
	}

	public function supports( string $field_key ): bool {
		return in_array( $field_key, [ 'nav_menu:item', 'custom_meta:field', 'term:seo_fields' ], true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		if ( 'nav_menu:item' === $field_key ) {
			return [
				'cap'       => 'edit_theme_options',
				'object_id' => null,
			];
		}

		if ( 'term:seo_fields' === $field_key ) {
			return [
				'cap'       => 'manage_categories',
				'object_id' => null,
			];
		}

		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		if ( 'nav_menu:item' === $field_key ) {
			$decoded = json_decode( $new_value_raw, true );
			$keys    = is_array( $decoded ) && ! empty( $decoded ) ? array_keys( $decoded ) : [ 'title', 'attr_title' ];
			$live    = $this->read_menu_item_fields( $post_id, $keys );
			return hash( 'sha256', 'nav_menu:item:' . (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( 'term:seo_fields' === $field_key ) {
			$decoded  = json_decode( $new_value_raw, true );
			$taxonomy = is_array( $decoded ) ? (string) ( $decoded['taxonomy'] ?? 'category' ) : 'category';
			$live     = $this->read_term_fields( $post_id, $taxonomy );
			return hash( 'sha256', 'term:seo_fields:' . $taxonomy . ':' . (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		$decoded  = json_decode( $new_value_raw, true );
		$meta_key = is_array( $decoded ) ? (string) ( $decoded['meta_key'] ?? '' ) : '';
		$live_val = '' !== $meta_key ? (string) get_post_meta( $post_id, $meta_key, true ) : '';
		return hash( 'sha256', 'custom_meta:field:' . $meta_key . ':' . $live_val );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		if ( 'nav_menu:item' === $field_key ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post || 'nav_menu_item' !== $post->post_type ) {
				return new WP_Error( 'mcp_invalid_menu_item', 'Target post is not a valid nav_menu_item.' );
			}
			$fields = json_decode( $new_value, true );
			if ( ! is_array( $fields ) || empty( $fields ) ) {
				return new WP_Error( 'mcp_invalid_menu_payload', 'Invalid nav_menu:item payload.' );
			}
			$latest_old = $this->read_menu_item_fields( $post_id, array_keys( $fields ) );
			if ( ! $this->write_menu_item_fields( $post_id, $fields ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to update nav_menu_item text.' );
			}
			return (string) wp_json_encode( $latest_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		if ( 'term:seo_fields' === $field_key ) {
			$payload = json_decode( $new_value, true );
			if ( ! is_array( $payload ) || empty( $payload['taxonomy'] ) ) {
				return new WP_Error( 'mcp_invalid_term_payload', 'Invalid term:seo_fields payload.' );
			}
			$taxonomy   = sanitize_key( (string) $payload['taxonomy'] );
			$latest_old = $this->read_term_fields( $post_id, $taxonomy, array_keys( $payload ) );
			$written    = $this->write_term_fields( $post_id, $taxonomy, $payload );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
			return (string) wp_json_encode( $latest_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		// custom_meta:field
		$payload = json_decode( $new_value, true );
		if ( ! is_array( $payload ) || empty( $payload['meta_key'] ) || ! array_key_exists( 'value', $payload ) ) {
			return new WP_Error( 'mcp_invalid_custom_meta_payload', 'Invalid custom_meta:field payload.' );
		}
		$meta_key = (string) $payload['meta_key'];
		if ( ! Tool_Site_Meta_Text::is_meta_key_allowed( $meta_key ) ) {
			return new WP_Error( 'mcp_meta_key_not_allowed', 'Target meta_key is not in the configured allowlist.' );
		}
		$raw_live = get_post_meta( $post_id, $meta_key, true );
		if ( is_array( $raw_live ) || is_object( $raw_live ) || ( is_string( $raw_live ) && function_exists( 'is_serialized' ) && is_serialized( $raw_live ) ) ) {
			return new WP_Error( 'mcp_non_scalar_meta', 'Target custom meta field is non-scalar and cannot be edited.' );
		}

		$latest_old = [
			'meta_key' => $meta_key,
			'value'    => (string) $raw_live,
		];
		$new_val    = (string) $payload['value'];
		if ( (string) $raw_live !== $new_val ) {
			if ( false === update_post_meta( $post_id, $meta_key, wp_slash( $new_val ) ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to update custom meta field.' );
			}
		}
		clean_post_cache( $post_id );

		return (string) wp_json_encode( $latest_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( 'nav_menu:item' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			$old_fields = json_decode( $old_value, true );
			if ( ! $force && is_array( $logged_new ) && ! empty( $logged_new ) ) {
				$live = $this->read_menu_item_fields( $post_id, array_keys( $logged_new ) );
				foreach ( $logged_new as $k => $expected ) {
					if ( ( $live[ $k ] ?? null ) !== $expected ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							'Current live nav menu item differs from logged applied state. Pass force=true or review before reverting.'
						);
					}
				}
			}
			if ( ! is_array( $old_fields ) || empty( $old_fields ) ) {
				return false;
			}
			return $this->write_menu_item_fields( $post_id, $old_fields );
		}

		if ( 'term:seo_fields' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			$old_data   = json_decode( $old_value, true );
			if ( ! is_array( $old_data ) || empty( $old_data['taxonomy'] ) ) {
				return false;
			}
			$taxonomy = sanitize_key( (string) $old_data['taxonomy'] );
			if ( ! $force && is_array( $logged_new ) ) {
				$live = $this->read_term_fields( $post_id, $taxonomy, array_keys( $logged_new ) );
				foreach ( $logged_new as $k => $expected ) {
					if ( 'taxonomy' === $k ) {
						continue;
					}
					if ( ( $live[ $k ] ?? null ) !== $expected ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							'Current live taxonomy term differs from logged applied state. Pass force=true or review before reverting.'
						);
					}
				}
			}
			$res = $this->write_term_fields( $post_id, $taxonomy, $old_data );
			return ! is_wp_error( $res ) && (bool) $res;
		}

		// custom_meta:field
		$logged_new = json_decode( $new_value, true );
		$old_data   = json_decode( $old_value, true );
		if ( ! is_array( $old_data ) || empty( $old_data['meta_key'] ) || ! array_key_exists( 'value', $old_data ) ) {
			return false;
		}
		$meta_key = (string) $old_data['meta_key'];
		if ( ! Tool_Site_Meta_Text::is_meta_key_allowed( $meta_key ) ) {
			return new WP_Error( 'mcp_meta_key_not_allowed', 'Target meta_key is no longer in the configured allowlist.' );
		}

		$live_val = (string) get_post_meta( $post_id, $meta_key, true );
		if ( ! $force && is_array( $logged_new ) && array_key_exists( 'value', $logged_new ) ) {
			if ( $live_val !== (string) $logged_new['value'] ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live custom meta value differs from logged applied state. Pass force=true or review before reverting.'
				);
			}
		}

		$restore = (string) $old_data['value'];
		if ( $live_val !== $restore ) {
			if ( false === update_post_meta( $post_id, $meta_key, wp_slash( $restore ) ) ) {
				return false;
			}
		}
		clean_post_cache( $post_id );
		return true;
	}

	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		if ( 'nav_menu:item' === $field_key ) {
			$expected = json_decode( $expected_new_value, true );
			if ( ! is_array( $expected ) || empty( $expected ) ) {
				return [
					'verified'  => false,
					'status'    => 'mismatch',
					'field_key' => $field_key,
				];
			}
			$actual = $this->read_menu_item_fields( $post_id, array_keys( $expected ) );
			foreach ( $expected as $k => $val ) {
				if ( ( $actual[ $k ] ?? null ) !== $val ) {
					return [
						'verified'  => false,
						'status'    => 'mismatch',
						'field_key' => $field_key,
					];
				}
			}
			return [
				'verified'  => true,
				'status'    => 'verified',
				'field_key' => $field_key,
			];
		}

		if ( 'term:seo_fields' === $field_key ) {
			$expected = json_decode( $expected_new_value, true );
			$taxonomy = is_array( $expected ) ? sanitize_key( (string) ( $expected['taxonomy'] ?? '' ) ) : '';
			if ( ! is_array( $expected ) || '' === $taxonomy ) {
				return [
					'verified'  => false,
					'status'    => 'mismatch',
					'field_key' => $field_key,
				];
			}
			$actual = $this->read_term_fields( $post_id, $taxonomy, array_keys( $expected ) );
			foreach ( $expected as $k => $val ) {
				if ( 'taxonomy' === $k ) {
					continue;
				}
				if ( ( $actual[ $k ] ?? null ) !== $val ) {
					return [
						'verified'  => false,
						'status'    => 'mismatch',
						'field_key' => $field_key,
					];
				}
			}
			return [
				'verified'  => true,
				'status'    => 'verified',
				'field_key' => $field_key,
			];
		}

		$expected = json_decode( $expected_new_value, true );
		$meta_key = is_array( $expected ) ? (string) ( $expected['meta_key'] ?? '' ) : '';
		if ( '' === $meta_key || ! array_key_exists( 'value', $expected ) ) {
			return [
				'verified'  => false,
				'status'    => 'mismatch',
				'field_key' => $field_key,
			];
		}
		$actual = (string) get_post_meta( $post_id, $meta_key, true );
		if ( $actual === (string) $expected['value'] ) {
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
		];
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<string, string>
	 */
	private function read_menu_item_fields( int $post_id, array $keys ): array {
		$post = get_post( $post_id );
		$out  = [];
		foreach ( $keys as $k ) {
			if ( 'title' === $k ) {
				$out['title'] = $post ? (string) $post->post_title : '';
			} elseif ( 'attr_title' === $k ) {
				$out['attr_title'] = $post ? (string) $post->post_excerpt : '';
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function write_menu_item_fields( int $post_id, array $fields ): bool {
		$update = [ 'ID' => $post_id ];
		$dirty  = false;
		if ( array_key_exists( 'title', $fields ) ) {
			$update['post_title'] = wp_slash( (string) $fields['title'] );
			$dirty                = true;
		}
		if ( array_key_exists( 'attr_title', $fields ) ) {
			$update['post_excerpt'] = wp_slash( (string) $fields['attr_title'] );
			$dirty                  = true;
		}
		if ( ! $dirty ) {
			return false;
		}
		$res = wp_update_post( $update, true );
		if ( is_wp_error( $res ) || 0 === $res ) {
			return false;
		}
		clean_post_cache( $post_id );
		return true;
	}

	private function resolve_adapter(): SEO_Adapter_Interface {
		return $this->adapter ?? Native_Adapter::detect_active_adapter();
	}

	/**
	 * @param array<int, string>|null $keys
	 * @return array<string, string>
	 */
	private function read_term_fields( int $term_id, string $taxonomy, ?array $keys = null ): array {
		$term    = get_term( $term_id, $taxonomy );
		$adapter = $this->resolve_adapter();
		$seo     = $adapter->get_term_seo( $term_id, $taxonomy ) ?? [];

		$all = [
			'taxonomy'        => $taxonomy,
			'description'     => ( $term && ! is_wp_error( $term ) ) ? (string) ( $term->description ?? '' ) : '',
			'seo_title'       => (string) ( $seo['title'] ?? '' ),
			'seo_description' => (string) ( $seo['description'] ?? '' ),
			'canonical'       => (string) ( $seo['canonical'] ?? '' ),
		];

		if ( null === $keys ) {
			return $all;
		}

		$out = [ 'taxonomy' => $taxonomy ];
		foreach ( $keys as $k ) {
			if ( array_key_exists( $k, $all ) ) {
				$out[ $k ] = $all[ $k ];
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return bool|WP_Error
	 */
	private function write_term_fields( int $term_id, string $taxonomy, array $fields ) {
		$lock_key   = 'wp_seo_mcp_term_mut_' . $term_id;
		$lock_token = Atomic_Lock::acquire( $lock_key, Atomic_Lock::LOCK_TTL_SECONDS, 1500 );
		if ( null === $lock_token ) {
			return new WP_Error( 'mcp_concurrent_mutation', 'Another mutation is currently in progress for this term.' );
		}

		try {
			if ( array_key_exists( 'description', $fields ) && function_exists( 'wp_update_term' ) ) {
				$res = wp_update_term( $term_id, $taxonomy, [ 'description' => (string) $fields['description'] ] );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}

			$seo_payload = [];
			if ( array_key_exists( 'seo_title', $fields ) ) {
				$seo_payload['title'] = (string) $fields['seo_title'];
			}
			if ( array_key_exists( 'seo_description', $fields ) ) {
				$seo_payload['description'] = (string) $fields['seo_description'];
			}
			if ( array_key_exists( 'canonical', $fields ) ) {
				$seo_payload['canonical'] = (string) $fields['canonical'];
			}

			if ( ! empty( $seo_payload ) ) {
				$ok = $this->resolve_adapter()->update_term_seo( $term_id, $taxonomy, $seo_payload );
				if ( ! $ok ) {
					return new WP_Error( 'mcp_apply_failed', 'Failed to update taxonomy term SEO metadata.' );
				}
			}

			return true;
		} finally {
			Atomic_Lock::release( $lock_key, $lock_token );
		}
	}
}
