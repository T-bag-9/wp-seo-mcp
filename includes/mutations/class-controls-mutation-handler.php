<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Controls_Mutation_Handler implements Mutation_Handler_Interface {

	private const SUPPORTED_KEYS = [
		'control:robots',
		'control:social',
		'control:featured_image',
		'term:seo',
	];

	private SEO_Adapter_Interface $adapter;

	public function __construct( SEO_Adapter_Interface $adapter ) {
		$this->adapter = $adapter;
	}

	public function supports( string $field_key ): bool {
		return in_array( $field_key, self::SUPPORTED_KEYS, true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		if ( 'term:seo' === $field_key ) {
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
		if ( 'control:robots' === $field_key ) {
			$robots = $this->normalize_robots_for_provider( $this->adapter->get_robots( $post_id ) );
			return hash( 'sha256', 'robots:' . (string) wp_json_encode( $robots, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( 'control:social' === $field_key ) {
			$new_payload = json_decode( $new_value_raw, true );
			$all         = $this->adapter->get_social( $post_id );
			$subset      = [];
			if ( is_array( $new_payload ) ) {
				foreach ( array_keys( $new_payload ) as $k ) {
					$subset[ $k ] = (string) ( $all[ $k ] ?? '' );
				}
			} else {
				$subset = $all;
			}
			return hash( 'sha256', 'social:' . (string) wp_json_encode( $subset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( 'control:featured_image' === $field_key ) {
			return hash( 'sha256', 'featured:' . (string) (int) get_post_meta( $post_id, '_thumbnail_id', true ) );
		}

		// term:seo
		$new_payload = json_decode( $new_value_raw, true );
		$taxonomy    = is_array( $new_payload ) ? sanitize_key( (string) ( $new_payload['taxonomy'] ?? '' ) ) : '';
		$current     = '' !== $taxonomy ? $this->adapter->get_term_seo( $post_id, $taxonomy ) : null;
		if ( null === $current ) {
			return hash( 'sha256', 'term_missing:' . $post_id . ':' . $taxonomy );
		}
		$subset = [ 'taxonomy' => $taxonomy ];
		if ( is_array( $new_payload ) ) {
			foreach ( array_keys( $new_payload ) as $k ) {
				if ( 'taxonomy' !== $k && array_key_exists( $k, $current ) ) {
					$subset[ $k ] = 'robots' === $k && is_array( $current[ $k ] )
						? $this->normalize_robots_for_provider( $current[ $k ] )
						: $current[ $k ];
				}
			}
		}
		return hash( 'sha256', 'term:' . (string) wp_json_encode( $subset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		if ( 'control:robots' === $field_key ) {
			$directives = json_decode( $new_value, true );
			if ( ! is_array( $directives ) ) {
				return new WP_Error( 'mcp_invalid_control_payload', 'Invalid staged robots payload.' );
			}
			$latest_old = (string) wp_json_encode( $this->adapter->get_robots( $post_id ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! $this->adapter->update_robots( $post_id, $directives ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to write robots directives.' );
			}
			return $latest_old;
		}

		if ( 'control:social' === $field_key ) {
			$payload = json_decode( $new_value, true );
			if ( ! is_array( $payload ) ) {
				return new WP_Error( 'mcp_invalid_control_payload', 'Invalid staged social metadata payload.' );
			}
			$current_all = $this->adapter->get_social( $post_id );
			$live_old    = [];
			foreach ( array_keys( $payload ) as $k ) {
				$live_old[ $k ] = (string) ( $current_all[ $k ] ?? '' );
			}
			$latest_old = (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! $this->adapter->update_social( $post_id, $payload ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to write social metadata.' );
			}
			return $latest_old;
		}

		if ( 'control:featured_image' === $field_key ) {
			$latest_old = (string) (int) get_post_meta( $post_id, '_thumbnail_id', true );
			if ( ! $this->write_featured_image( $post_id, $new_value ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to set featured image.' );
			}
			return $latest_old;
		}

		// term:seo
		$payload  = json_decode( $new_value, true );
		$taxonomy = is_array( $payload ) ? sanitize_key( (string) ( $payload['taxonomy'] ?? '' ) ) : '';
		if ( ! is_array( $payload ) || '' === $taxonomy ) {
			return new WP_Error( 'mcp_invalid_term_payload', 'Invalid staged taxonomy SEO payload.' );
		}

		$current = $this->adapter->get_term_seo( $post_id, $taxonomy );
		if ( null === $current ) {
			return new WP_Error( 'mcp_term_not_found', 'Taxonomy term not found.' );
		}

		$live_old = [ 'taxonomy' => $taxonomy ];
		foreach ( $payload as $k => $v ) {
			if ( 'taxonomy' !== $k && array_key_exists( $k, $current ) ) {
				$live_old[ $k ] = $current[ $k ];
			}
		}
		$latest_old = (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( ! $this->adapter->update_term_seo( $post_id, $taxonomy, $payload ) ) {
			return new WP_Error( 'mcp_apply_failed', 'Failed to update taxonomy SEO settings.' );
		}

		return $latest_old;
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( 'control:robots' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			if ( ! $force && is_array( $logged_new ) ) {
				$live_norm   = $this->normalize_robots_for_provider( $this->adapter->get_robots( $post_id ) );
				$logged_norm = $this->normalize_robots_for_provider( $logged_new );
				if ( $live_norm !== $logged_norm ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live robots directives differ from logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}

			$old_directives = json_decode( $old_value, true );
			return is_array( $old_directives ) && $this->adapter->update_robots( $post_id, $old_directives );
		}

		if ( 'control:social' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			if ( ! $force && is_array( $logged_new ) ) {
				$live_social = $this->adapter->get_social( $post_id );
				foreach ( $logged_new as $k => $v ) {
					if ( (string) ( $live_social[ $k ] ?? '' ) !== (string) $v ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							'Current live social metadata differs from logged applied state (manual edit detected). Pass force=true or review before reverting.'
						);
					}
				}
			}

			$old_social = json_decode( $old_value, true );
			return is_array( $old_social ) && $this->adapter->update_social( $post_id, $old_social );
		}

		if ( 'control:featured_image' === $field_key ) {
			if ( ! $force ) {
				$live_aid = (int) get_post_meta( $post_id, '_thumbnail_id', true );
				if ( $live_aid !== (int) $new_value ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live featured image differs from logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}

			return $this->write_featured_image( $post_id, $old_value );
		}

		// term:seo
		$logged_new = json_decode( $new_value, true );
		$old_term   = json_decode( $old_value, true );
		$taxonomy   = is_array( $old_term ) ? sanitize_key( (string) ( $old_term['taxonomy'] ?? '' ) ) : '';
		if ( '' === $taxonomy && is_array( $logged_new ) ) {
			$taxonomy = sanitize_key( (string) ( $logged_new['taxonomy'] ?? '' ) );
		}

		if ( ! $force && is_array( $logged_new ) && '' !== $taxonomy ) {
			$live_term = $this->adapter->get_term_seo( $post_id, $taxonomy );
			if ( null === $live_term ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Target taxonomy term no longer exists. Pass force=true or review before reverting.'
				);
			}
			foreach ( $logged_new as $k => $v ) {
				if ( 'taxonomy' === $k ) {
					continue;
				}
				if ( 'robots' === $k && is_array( $v ) && is_array( $live_term[ $k ] ?? null ) ) {
					if ( $this->normalize_robots_for_provider( $live_term[ $k ] ) !== $this->normalize_robots_for_provider( $v ) ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							'Current live taxonomy robots differ from logged applied state (manual edit detected). Pass force=true or review before reverting.'
						);
					}
					continue;
				}
				if ( ( $live_term[ $k ] ?? null ) !== $v ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live taxonomy SEO differs from logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}
		}

		return is_array( $old_term ) && '' !== $taxonomy && $this->adapter->update_term_seo( $post_id, $taxonomy, $old_term );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write) برای robots، social، featured_image و term:seo.
	 *
	 * @return array{verified: bool, status: string, field_key: string, mismatched_fields?: string[]}
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		if ( 'control:robots' === $field_key ) {
			$expected = json_decode( $expected_new_value, true );
			if ( ! is_array( $expected ) ) {
				return [ 'verified' => false, 'status' => 'unverifiable', 'field_key' => $field_key ];
			}
			$live_norm     = $this->normalize_robots_for_provider( $this->adapter->get_robots( $post_id ) );
			$expected_norm = $this->normalize_robots_for_provider( $expected );
			$ok            = $live_norm === $expected_norm;
			return [
				'verified'  => $ok,
				'status'    => $ok ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		if ( 'control:social' === $field_key ) {
			$expected = json_decode( $expected_new_value, true );
			if ( ! is_array( $expected ) ) {
				return [ 'verified' => false, 'status' => 'unverifiable', 'field_key' => $field_key ];
			}
			$live       = $this->adapter->get_social( $post_id );
			$mismatched = [];
			foreach ( $expected as $k => $v ) {
				if ( (string) ( $live[ $k ] ?? '' ) !== (string) $v ) {
					$mismatched[] = (string) $k;
				}
			}
			return empty( $mismatched )
				? [ 'verified' => true, 'status' => 'verified', 'field_key' => $field_key ]
				: [ 'verified' => false, 'status' => 'mismatch', 'field_key' => $field_key, 'mismatched_fields' => $mismatched ];
		}

		if ( 'control:featured_image' === $field_key ) {
			$live_aid = (int) get_post_meta( $post_id, '_thumbnail_id', true );
			$ok       = $live_aid === (int) $expected_new_value;
			return [
				'verified'  => $ok,
				'status'    => $ok ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		// term:seo
		$expected = json_decode( $expected_new_value, true );
		$taxonomy = is_array( $expected ) ? sanitize_key( (string) ( $expected['taxonomy'] ?? '' ) ) : '';
		if ( ! is_array( $expected ) || '' === $taxonomy ) {
			return [ 'verified' => false, 'status' => 'unverifiable', 'field_key' => $field_key ];
		}
		$live = $this->adapter->get_term_seo( $post_id, $taxonomy );
		if ( ! is_array( $live ) ) {
			return [ 'verified' => false, 'status' => 'mismatch', 'field_key' => $field_key ];
		}
		$mismatched = [];
		foreach ( $expected as $k => $v ) {
			if ( 'taxonomy' === $k ) {
				continue;
			}
			if ( 'robots' === $k && is_array( $v ) ) {
				$live_r = $this->normalize_robots_for_provider( is_array( $live['robots'] ?? null ) ? $live['robots'] : [] );
				$exp_r  = $this->normalize_robots_for_provider( $v );
				if ( $live_r !== $exp_r ) {
					$mismatched[] = 'robots';
				}
			} elseif ( (string) ( $live[ $k ] ?? '' ) !== (string) $v ) {
				$mismatched[] = (string) $k;
			}
		}

		return empty( $mismatched )
			? [ 'verified' => true, 'status' => 'verified', 'field_key' => $field_key ]
			: [ 'verified' => false, 'status' => 'mismatch', 'field_key' => $field_key, 'mismatched_fields' => $mismatched ];
	}

	/**
	 * نرمال‌سازی آرایه robots برای مقایسه بدون حساسیت به ترتیب و متناسب با دستورات ذخیره‌پذیر هر افزونه سئو.
	 *
	 * @return string[]
	 */
	private function normalize_robots_for_provider( array $directives ): array {
		$provider = $this->adapter->get_provider_name();
		$ignored  = [];
		if ( in_array( $provider, [ 'seopress', 'aioseo' ], true ) ) {
			$ignored = [ 'index', 'follow' ];
		} elseif ( 'yoast' === $provider ) {
			$ignored = [ 'follow' ];
		}

		$out = [];
		foreach ( array_values( $directives ) as $item ) {
			$val = (string) $item;
			if ( ! empty( $ignored ) && in_array( $val, $ignored, true ) ) {
				continue;
			}
			$out[] = $val;
		}

		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	private function write_featured_image( int $post_id, string $attachment_id_str ): bool {
		$aid = (int) $attachment_id_str;
		if ( $aid <= 0 ) {
			delete_post_meta( $post_id, '_thumbnail_id' );
			clean_post_cache( $post_id );
			return true;
		}
		$cur = (int) get_post_meta( $post_id, '_thumbnail_id', true );
		if ( $cur === $aid ) {
			return true;
		}
		$saved = update_post_meta( $post_id, '_thumbnail_id', $aid );
		clean_post_cache( $post_id );
		return false !== $saved;
	}
}
