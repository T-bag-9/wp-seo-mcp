<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use Throwable;
use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WooCommerce_Mutation_Handler implements Mutation_Handler_Interface {

	public const FIELD_IDENTIFIERS       = 'woo:identifiers';
	public const FIELD_SHORT_DESCRIPTION = 'woo:short_description';
	public const FIELD_DESCRIPTION       = 'woo:description';
	public const FIELD_GALLERY_ALTS      = 'woo:gallery_alts';
	public const FIELD_ROBOTS            = 'woo:robots';

	private const SUPPORTED_KEYS = [
		self::FIELD_IDENTIFIERS,
		self::FIELD_SHORT_DESCRIPTION,
		self::FIELD_DESCRIPTION,
		self::FIELD_GALLERY_ALTS,
		self::FIELD_ROBOTS,
	];

	private const IDENTIFIER_KEYS = [
		'global_unique_id',
		'sku',
		'brand_slug',
	];

	private SEO_Adapter_Interface $adapter;

	public function __construct( SEO_Adapter_Interface $adapter ) {
		$this->adapter = $adapter;
	}

	public function supports( string $field_key ): bool {
		return in_array( $field_key, self::SUPPORTED_KEYS, true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		if ( self::FIELD_ROBOTS === $field_key ) {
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
		switch ( $field_key ) {
			case self::FIELD_IDENTIFIERS:
				$decoded = json_decode( $new_value_raw, true );
				$keys    = is_array( $decoded )
					? array_values( array_intersect( self::IDENTIFIER_KEYS, array_keys( $decoded ) ) )
					: self::IDENTIFIER_KEYS;
				if ( empty( $keys ) ) {
					$keys = self::IDENTIFIER_KEYS;
				}
				sort( $keys );
				$state = $this->read_identifiers( $post_id, $keys );
				return hash( 'sha256', 'woo:identifiers:' . $post_id . ':' . $this->encode_json( $state ) );

			case self::FIELD_SHORT_DESCRIPTION:
				return hash( 'sha256', 'woo:short_description:' . $post_id . ':' . $this->read_short_description( $post_id ) );

			case self::FIELD_DESCRIPTION:
				return hash( 'sha256', 'woo:description:' . $post_id . ':' . $this->read_description( $post_id ) );

			case self::FIELD_GALLERY_ALTS:
				$decoded = json_decode( $new_value_raw, true );
				$ids     = [];
				if ( is_array( $decoded ) && isset( $decoded['items'] ) && is_array( $decoded['items'] ) ) {
					foreach ( $decoded['items'] as $row ) {
						if ( is_array( $row ) && isset( $row['attachment_id'] ) ) {
							$aid = (int) $row['attachment_id'];
							if ( $aid > 0 ) {
								$ids[] = $aid;
							}
						}
					}
				}
				if ( empty( $ids ) ) {
					$ids = self::get_product_image_ids( $post_id );
				}
				$ids = array_values( array_unique( $ids ) );
				sort( $ids );
				$state = $this->read_gallery_alts( $ids );
				return hash( 'sha256', 'woo:gallery_alts:' . $post_id . ':' . $this->encode_json( $state ) );

			case self::FIELD_ROBOTS:
				$robots = $this->normalize_robots( $this->adapter->get_robots( $post_id ) );
				return hash( 'sha256', 'woo:robots:' . $post_id . ':' . $this->encode_json( $robots ) );

			default:
				return hash( 'sha256', 'woo:unknown:' . $field_key . ':' . $post_id );
		}
	}

	/**
	 * @return string|WP_Error
	 */
	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
			return new WP_Error( 'mcp_product_not_found', 'Target post is not a valid WooCommerce product.' );
		}

		switch ( $field_key ) {
			case self::FIELD_IDENTIFIERS:
				return $this->apply_identifiers( $post_id, $new_value );

			case self::FIELD_SHORT_DESCRIPTION:
				$latest_old = $this->read_short_description( $post_id );
				if ( function_exists( 'wp_save_post_revision' ) ) {
					wp_save_post_revision( $post_id );
				}
				$ok = $this->write_short_description( $post_id, $new_value );
				return is_wp_error( $ok ) ? $ok : $latest_old;

			case self::FIELD_DESCRIPTION:
				if ( Elementor_DOM_Helper::is_elementor_post( $post_id ) ) {
					return new WP_Error(
						'mcp_elementor_locked',
						'Product long description is built with Elementor; use edit_elementor_text instead.'
					);
				}
				$latest_old = $this->read_description( $post_id );
				if ( function_exists( 'wp_save_post_revision' ) ) {
					wp_save_post_revision( $post_id );
				}
				$ok = $this->write_description( $post_id, $new_value );
				return is_wp_error( $ok ) ? $ok : $latest_old;

			case self::FIELD_GALLERY_ALTS:
				return $this->apply_gallery_alts( $post_id, $new_value );

			case self::FIELD_ROBOTS:
				$decoded = json_decode( $new_value, true );
				if ( ! is_array( $decoded ) ) {
					return new WP_Error( 'mcp_invalid_payload', 'Invalid robots directives payload.' );
				}
				$directives = $this->normalize_robots( $decoded );
				$latest_old = $this->encode_json( $this->normalize_robots( $this->adapter->get_robots( $post_id ) ) );
				if ( ! $this->adapter->update_robots( $post_id, $directives ) ) {
					return new WP_Error( 'mcp_apply_failed', 'Failed to update product robots directives.' );
				}
				return $latest_old;

			default:
				return new WP_Error( 'mcp_unsupported_field_key', sprintf( 'Unsupported WooCommerce field_key "%s".', $field_key ) );
		}
	}

	/**
	 * @return bool|WP_Error
	 */
	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
			return new WP_Error( 'mcp_product_not_found', 'Target post is not a valid WooCommerce product.' );
		}

		switch ( $field_key ) {
			case self::FIELD_IDENTIFIERS:
				return $this->rollback_identifiers( $post_id, $old_value, $new_value, $force );

			case self::FIELD_SHORT_DESCRIPTION:
				if ( ! $force && $this->read_short_description( $post_id ) !== $new_value ) {
					return $this->conflict_error();
				}
				$ok = $this->write_short_description( $post_id, $old_value );
				return is_wp_error( $ok ) ? $ok : true;

			case self::FIELD_DESCRIPTION:
				if ( ! $force && $this->read_description( $post_id ) !== $new_value ) {
					return $this->conflict_error();
				}
				$ok = $this->write_description( $post_id, $old_value );
				return is_wp_error( $ok ) ? $ok : true;

			case self::FIELD_GALLERY_ALTS:
				return $this->rollback_gallery_alts( $post_id, $old_value, $new_value, $force );

			case self::FIELD_ROBOTS:
				$old_directives = json_decode( $old_value, true );
				$new_directives = json_decode( $new_value, true );
				if ( ! is_array( $old_directives ) || ! is_array( $new_directives ) ) {
					return new WP_Error( 'mcp_invalid_payload', 'Corrupt robots rollback payload.' );
				}
				if ( ! $force ) {
					$live     = $this->normalize_robots( $this->adapter->get_robots( $post_id ) );
					$expected = $this->normalize_robots( $new_directives );
					if ( $live !== $expected ) {
						return $this->conflict_error();
					}
				}
				return $this->adapter->update_robots( $post_id, $this->normalize_robots( $old_directives ) );

			default:
				return new WP_Error( 'mcp_unsupported_field_key', sprintf( 'Unsupported WooCommerce field_key "%s".', $field_key ) );
		}
	}

	/**
	 * Return unique attachment IDs belonging to a product's featured image and gallery.
	 *
	 * @return int[]
	 */
	public static function get_product_image_ids( int $post_id ): array {
		$thumb_id    = (int) get_post_meta( $post_id, '_thumbnail_id', true );
		$gallery_raw = trim( (string) get_post_meta( $post_id, '_product_image_gallery', true ) );
		$gallery_ids = '' !== $gallery_raw
			? array_values( array_filter( array_map( 'intval', explode( ',', $gallery_raw ) ) ) )
			: [];

		$ids = array_values( array_unique( array_filter( array_merge( [ $thumb_id ], $gallery_ids ) ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Check whether another non-trashed product already owns the given SKU.
	 */
	public static function find_duplicate_sku_post_id( string $sku, int $exclude_post_id ): int {
		$sku = trim( $sku );
		if ( '' === $sku ) {
			return 0;
		}

		if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
			$existing = (int) wc_get_product_id_by_sku( $sku );
			return ( $existing > 0 && $existing !== $exclude_post_id ) ? $existing : 0;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->postmeta ) || empty( $wpdb->posts ) ) {
			return 0;
		}

		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_sku'
				   AND pm.meta_value = %s
				   AND pm.post_id != %d
				   AND p.post_status != 'trash'
				 LIMIT 1",
				$sku,
				$exclude_post_id
			)
		);

		return $found > 0 ? $found : 0;
	}

	/**
	 * @return string|WP_Error
	 */
	private function apply_identifiers( int $post_id, string $new_value ) {
		$payload = json_decode( $new_value, true );
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'mcp_invalid_payload', 'Invalid woo:identifiers JSON payload.' );
		}

		$keys = array_values( array_intersect( self::IDENTIFIER_KEYS, array_keys( $payload ) ) );
		if ( empty( $keys ) ) {
			return new WP_Error( 'mcp_no_fields_provided', 'No supported WooCommerce identifier fields provided.' );
		}
		sort( $keys );

		$latest_old = $this->read_identifiers( $post_id, $keys );
		$written    = $this->write_identifiers( $post_id, $payload, $keys );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return $this->encode_json( $latest_old );
	}

	/**
	 * @return bool|WP_Error
	 */
	private function rollback_identifiers( int $post_id, string $old_value, string $new_value, bool $force ) {
		$old_map = json_decode( $old_value, true );
		$new_map = json_decode( $new_value, true );
		if ( ! is_array( $old_map ) || ! is_array( $new_map ) ) {
			return new WP_Error( 'mcp_invalid_payload', 'Corrupt woo:identifiers rollback payload.' );
		}

		$keys = array_values( array_intersect( self::IDENTIFIER_KEYS, array_keys( $old_map ) ) );
		sort( $keys );

		if ( ! $force ) {
			$live     = $this->read_identifiers( $post_id, $keys );
			$expected = [];
			foreach ( $keys as $k ) {
				$expected[ $k ] = (string) ( $new_map[ $k ] ?? '' );
			}
			if ( $live !== $expected ) {
				return $this->conflict_error();
			}
		}

		$written = $this->write_identifiers( $post_id, $old_map, $keys );
		return is_wp_error( $written ) ? $written : true;
	}

	/**
	 * @param string[] $keys
	 * @return array<string, string>
	 */
	private function read_identifiers( int $post_id, array $keys ): array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		$state   = [];

		foreach ( $keys as $key ) {
			if ( 'sku' === $key ) {
				$state['sku'] = ( is_object( $product ) && method_exists( $product, 'get_sku' ) )
					? (string) $product->get_sku()
					: (string) get_post_meta( $post_id, '_sku', true );
			} elseif ( 'global_unique_id' === $key ) {
				$state['global_unique_id'] = ( is_object( $product ) && method_exists( $product, 'get_global_unique_id' ) )
					? (string) $product->get_global_unique_id()
					: (string) get_post_meta( $post_id, '_global_unique_id', true );
			} elseif ( 'brand_slug' === $key ) {
				$slug = '';
				if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ) ) {
					$terms = wp_get_object_terms( $post_id, 'product_brand', [ 'fields' => 'slugs' ] );
					if ( is_array( $terms ) && ! empty( $terms ) && is_string( $terms[0] ) ) {
						$slug = $terms[0];
					}
				}
				$state['brand_slug'] = $slug;
			}
		}

		return $state;
	}

	/**
	 * @param string[] $keys
	 * @return true|WP_Error
	 */
	private function write_identifiers( int $post_id, array $payload, array $keys ) {
		if ( in_array( 'sku', $keys, true ) ) {
			$sku = trim( (string) ( $payload['sku'] ?? '' ) );
			if ( '' !== $sku ) {
				$dup_id = self::find_duplicate_sku_post_id( $sku, $post_id );
				if ( $dup_id > 0 ) {
					return new WP_Error(
						'mcp_woo_duplicate_sku',
						sprintf( 'SKU "%s" is already assigned to product #%d.', $sku, $dup_id )
					);
				}
			}
		}

		$brand_term_id = null;
		if ( in_array( 'brand_slug', $keys, true ) ) {
			if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_brand' ) ) {
				return new WP_Error( 'mcp_woo_brand_taxonomy_missing', 'Taxonomy "product_brand" is not registered on this site.' );
			}
			$brand_slug = sanitize_title( (string) ( $payload['brand_slug'] ?? '' ) );
			if ( '' !== $brand_slug ) {
				$term = get_term_by( 'slug', $brand_slug, 'product_brand' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error(
						'mcp_woo_brand_not_found',
						sprintf( 'Brand slug "%s" does not exist in product_brand taxonomy.', $brand_slug )
					);
				}
				$brand_term_id = (int) $term->term_id;
			} else {
				$brand_term_id = 0;
			}
		}

		$product       = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		$needs_wc_save = false;

		if ( in_array( 'sku', $keys, true ) ) {
			$sku = trim( (string) ( $payload['sku'] ?? '' ) );
			if ( is_object( $product ) && method_exists( $product, 'set_sku' ) ) {
				try {
					$product->set_sku( $sku );
					$needs_wc_save = true;
				} catch ( Throwable $e ) {
					return new WP_Error( 'mcp_woo_sku_error', $e->getMessage() );
				}
			} elseif ( '' === $sku ) {
				delete_post_meta( $post_id, '_sku' );
			} else {
				update_post_meta( $post_id, '_sku', wp_slash( $sku ) );
			}
		}

		if ( in_array( 'global_unique_id', $keys, true ) ) {
			$gtin = trim( (string) ( $payload['global_unique_id'] ?? '' ) );
			if ( is_object( $product ) && method_exists( $product, 'set_global_unique_id' ) ) {
				try {
					$product->set_global_unique_id( $gtin );
					$needs_wc_save = true;
				} catch ( Throwable $e ) {
					return new WP_Error( 'mcp_woo_gtin_error', $e->getMessage() );
				}
			} elseif ( '' === $gtin ) {
				delete_post_meta( $post_id, '_global_unique_id' );
			} else {
				update_post_meta( $post_id, '_global_unique_id', wp_slash( $gtin ) );
			}
		}

		if ( $needs_wc_save && is_object( $product ) && method_exists( $product, 'save' ) ) {
			$product->save();
		}

		if ( null !== $brand_term_id ) {
			$res = wp_set_object_terms(
				$post_id,
				$brand_term_id > 0 ? [ $brand_term_id ] : [],
				'product_brand',
				false
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}

		$this->flush_product_cache( $post_id );
		return true;
	}

	private function read_short_description( int $post_id ): string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( is_object( $product ) && method_exists( $product, 'get_short_description' ) ) {
			return (string) $product->get_short_description();
		}
		$post = get_post( $post_id );
		return $post instanceof WP_Post ? (string) $post->post_excerpt : '';
	}

	/**
	 * @return true|WP_Error
	 */
	private function write_short_description( int $post_id, string $value ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( is_object( $product ) && method_exists( $product, 'set_short_description' ) && method_exists( $product, 'save' ) ) {
			$product->set_short_description( $value );
			$product->save();
			$this->flush_product_cache( $post_id );
			return true;
		}

		$res = wp_update_post(
			[
				'ID'           => $post_id,
				'post_excerpt' => wp_slash( $value ),
			],
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$this->flush_product_cache( $post_id );
		return true;
	}

	private function read_description( int $post_id ): string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( is_object( $product ) && method_exists( $product, 'get_description' ) ) {
			return (string) $product->get_description();
		}
		$post = get_post( $post_id );
		return $post instanceof WP_Post ? (string) $post->post_content : '';
	}

	/**
	 * @return true|WP_Error
	 */
	private function write_description( int $post_id, string $value ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( is_object( $product ) && method_exists( $product, 'set_description' ) && method_exists( $product, 'save' ) ) {
			$product->set_description( $value );
			$product->save();
			$this->flush_product_cache( $post_id );
			return true;
		}

		$res = wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => wp_slash( $value ),
			],
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$this->flush_product_cache( $post_id );
		return true;
	}

	/**
	 * @return string|WP_Error
	 */
	private function apply_gallery_alts( int $post_id, string $new_value ) {
		$decoded = json_decode( $new_value, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['items'] ) || ! is_array( $decoded['items'] ) ) {
			return new WP_Error( 'mcp_invalid_payload', 'Invalid woo:gallery_alts payload.' );
		}

		$allowed_ids = self::get_product_image_ids( $post_id );
		$items       = [];
		$ids         = [];
		foreach ( $decoded['items'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$aid = (int) ( $row['attachment_id'] ?? 0 );
			if ( $aid <= 0 || ! in_array( $aid, $allowed_ids, true ) ) {
				return new WP_Error(
					'mcp_woo_invalid_gallery_attachment',
					sprintf( 'Attachment #%d does not belong to product #%d featured image or gallery.', $aid, $post_id )
				);
			}
			$items[ $aid ] = (string) ( $row['alt'] ?? '' );
			$ids[]         = $aid;
		}

		if ( empty( $items ) ) {
			return new WP_Error( 'mcp_empty_gallery_alts', 'No valid gallery image ALT items provided.' );
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		$latest_old = $this->read_gallery_alts( $ids );

		foreach ( $ids as $aid ) {
			$alt = $items[ $aid ];
			if ( '' === $alt ) {
				delete_post_meta( $aid, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $aid, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
		}

		return $this->encode_json( $latest_old );
	}

	/**
	 * @return bool|WP_Error
	 */
	private function rollback_gallery_alts( int $post_id, string $old_value, string $new_value, bool $force ) {
		$old_decoded = json_decode( $old_value, true );
		$new_decoded = json_decode( $new_value, true );
		if (
			! is_array( $old_decoded ) || ! isset( $old_decoded['items'] ) || ! is_array( $old_decoded['items'] )
			|| ! is_array( $new_decoded ) || ! isset( $new_decoded['items'] ) || ! is_array( $new_decoded['items'] )
		) {
			return new WP_Error( 'mcp_invalid_payload', 'Corrupt woo:gallery_alts rollback payload.' );
		}

		$new_map = [];
		foreach ( $new_decoded['items'] as $row ) {
			if ( is_array( $row ) && isset( $row['attachment_id'] ) ) {
				$new_map[ (int) $row['attachment_id'] ] = (string) ( $row['alt'] ?? '' );
			}
		}

		if ( ! $force ) {
			foreach ( $new_map as $aid => $expected_alt ) {
				$live_alt = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
				if ( $live_alt !== $expected_alt ) {
					return $this->conflict_error();
				}
			}
		}

		foreach ( $old_decoded['items'] as $row ) {
			if ( ! is_array( $row ) || empty( $row['attachment_id'] ) ) {
				continue;
			}
			$aid = (int) $row['attachment_id'];
			$alt = (string) ( $row['alt'] ?? '' );
			if ( '' === $alt ) {
				delete_post_meta( $aid, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $aid, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
		}

		$this->flush_product_cache( $post_id );
		return true;
	}

	/**
	 * @param int[] $attachment_ids
	 * @return array{items: array<int, array{attachment_id: int, alt: string}>}
	 */
	private function read_gallery_alts( array $attachment_ids ): array {
		$items = [];
		foreach ( $attachment_ids as $aid ) {
			$items[] = [
				'attachment_id' => $aid,
				'alt'           => (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ),
			];
		}
		return [ 'items' => $items ];
	}

	/**
	 * @param mixed[] $directives
	 * @return string[]
	 */
	private function normalize_robots( array $directives ): array {
		$allowed = [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' ];
		$clean   = [];
		foreach ( $directives as $d ) {
			if ( is_string( $d ) ) {
				$key = sanitize_key( $d );
				if ( in_array( $key, $allowed, true ) ) {
					$clean[] = $key;
				}
			}
		}
		$clean = array_values( array_unique( $clean ) );
		sort( $clean );
		return $clean;
	}

	private function flush_product_cache( int $post_id ): void {
		clean_post_cache( $post_id );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $post_id );
		}
	}

	private function conflict_error(): WP_Error {
		return new WP_Error(
			'mcp_rollback_conflict',
			'Current live WooCommerce product value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
		);
	}

	private function encode_json( array $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
