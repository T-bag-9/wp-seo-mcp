<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RankMath_Adapter implements SEO_Adapter_Interface {

	private const META_MAP = [
		'title'         => 'rank_math_title',
		'description'   => 'rank_math_description',
		'focus_keyword' => 'rank_math_focus_keyword',
		'canonical'     => 'rank_math_canonical_url',
	];

	private const SOCIAL_MAP = [
		'og_title'             => 'rank_math_facebook_title',
		'og_description'       => 'rank_math_facebook_description',
		'og_image_id'          => 'rank_math_facebook_image_id',
		'og_image'             => 'rank_math_facebook_image',
		'twitter_title'        => 'rank_math_twitter_title',
		'twitter_description'  => 'rank_math_twitter_description',
		'twitter_use_facebook' => 'rank_math_twitter_use_facebook',
	];

	public function get_provider_name(): string {
		return 'rankmath';
	}

	public function get_supported_fields(): array {
		return array_keys( self::META_MAP );
	}

	public function get_capabilities(): array {
		return [
			'robots'             => true,
			'social'             => true,
			'taxonomy'           => true,
			'sitemap_exclusions' => true,
			'schema_audit'       => true,
			'schema_hook'        => true,
		];
	}

	public function get_meta( int $post_id ): array {
		$result = [];
		foreach ( self::META_MAP as $field => $meta_key ) {
			$result[ $field ] = (string) get_post_meta( $post_id, $meta_key, true );
		}
		return $result;
	}

	public function get_field( int $post_id, string $field ): string {
		if ( ! isset( self::META_MAP[ $field ] ) ) {
			return '';
		}
		return (string) get_post_meta( $post_id, self::META_MAP[ $field ], true );
	}

	public function update_field( int $post_id, string $field, string $value ): bool {
		if ( ! isset( self::META_MAP[ $field ] ) ) {
			return false;
		}

		$meta_key = self::META_MAP[ $field ];
		$current  = (string) get_post_meta( $post_id, $meta_key, true );

		if ( $current === $value ) {
			return true;
		}

		if ( '' === $value ) {
			delete_post_meta( $post_id, $meta_key );
			clean_post_cache( $post_id );
			return true;
		}

		$ok = false !== update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
		if ( $ok ) {
			clean_post_cache( $post_id );
		}
		return $ok;
	}

	public function get_robots( int $post_id ): array {
		$raw = maybe_unserialize( get_post_meta( $post_id, 'rank_math_robots', true ) );
		return is_array( $raw ) ? array_values( array_map( 'strval', $raw ) ) : [];
	}

	public function update_robots( int $post_id, array $directives ): bool {
		$clean = array_values( array_map( 'strval', $directives ) );
		if ( empty( $clean ) ) {
			delete_post_meta( $post_id, 'rank_math_robots' );
			clean_post_cache( $post_id );
			return true;
		}

		$current = $this->get_robots( $post_id );
		if ( $current === $clean ) {
			return true;
		}

		$saved = update_post_meta( $post_id, 'rank_math_robots', $clean );
		clean_post_cache( $post_id );
		return false !== $saved;
	}

	public function get_social( int $post_id ): array {
		$out = [];
		foreach ( self::SOCIAL_MAP as $field => $meta_key ) {
			$out[ $field ] = (string) get_post_meta( $post_id, $meta_key, true );
		}
		return $out;
	}

	public function update_social( int $post_id, array $payload ): bool {
		foreach ( $payload as $k => $v ) {
			if ( ! isset( self::SOCIAL_MAP[ $k ] ) ) {
				continue;
			}
			$meta_key = self::SOCIAL_MAP[ $k ];
			$val      = (string) $v;
			if ( '' === $val ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				$cur = (string) get_post_meta( $post_id, $meta_key, true );
				if ( $cur !== $val && false === update_post_meta( $post_id, $meta_key, wp_slash( $val ) ) ) {
					return false;
				}
			}
		}

		clean_post_cache( $post_id );
		return true;
	}

	public function get_term_seo( int $term_id, string $taxonomy ): ?array {
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}
		$robots_raw = maybe_unserialize( get_term_meta( $term_id, 'rank_math_robots', true ) );
		return [
			'name'             => (string) $term->name,
			'slug'             => (string) $term->slug,
			'term_description' => (string) $term->description,
			'seo_title'        => (string) get_term_meta( $term_id, 'rank_math_title', true ),
			'seo_description'  => (string) get_term_meta( $term_id, 'rank_math_description', true ),
			'robots'           => is_array( $robots_raw ) ? array_values( array_map( 'strval', $robots_raw ) ) : [],
		];
	}

	public function update_term_seo( int $term_id, string $taxonomy, array $payload ): bool {
		$taxonomy = sanitize_key( $taxonomy );
		if ( '' === $taxonomy ) {
			return false;
		}

		if ( array_key_exists( 'term_description', $payload ) ) {
			$res = wp_update_term( $term_id, $taxonomy, [ 'description' => (string) $payload['term_description'] ] );
			if ( is_wp_error( $res ) ) {
				return false;
			}
		}

		foreach ( [ 'seo_title' => 'rank_math_title', 'seo_description' => 'rank_math_description' ] as $key => $meta_key ) {
			if ( array_key_exists( $key, $payload ) ) {
				$val = (string) $payload[ $key ];
				if ( '' === $val ) {
					delete_term_meta( $term_id, $meta_key );
				} else {
					$cur = (string) get_term_meta( $term_id, $meta_key, true );
					if ( $cur !== $val && false === update_term_meta( $term_id, $meta_key, wp_slash( $val ) ) ) {
						return false;
					}
				}
			}
		}

		if ( array_key_exists( 'robots', $payload ) && is_array( $payload['robots'] ) ) {
			$clean_robots = array_values( array_map( 'strval', $payload['robots'] ) );
			if ( empty( $clean_robots ) ) {
				delete_term_meta( $term_id, 'rank_math_robots' );
			} else {
				update_term_meta( $term_id, 'rank_math_robots', $clean_robots );
			}
		}

		if ( function_exists( 'clean_term_cache' ) ) {
			clean_term_cache( $term_id, $taxonomy );
		}

		return true;
	}

	public function get_sitemap_excluded_post_ids(): array {
		$sitemap_opts = get_option( 'rank-math-options-sitemap', [] );
		if ( ! is_array( $sitemap_opts ) ) {
			return [];
		}

		$raw = $sitemap_opts['exclude_posts'] ?? '';
		if ( is_array( $raw ) ) {
			return array_values( array_filter( array_map( 'intval', $raw ) ) );
		}
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			return array_values( array_filter( array_map( 'intval', explode( ',', $raw ) ) ) );
		}
		return [];
	}

	public function get_post_schemas( int $post_id ): array {
		global $wpdb;

		$like = $wpdb->esc_like( 'rank_math_schema_' ) . '%';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s LIMIT %d",
				$post_id,
				$like,
				50
			),
			ARRAY_A
		);

		$schemas = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$val = maybe_unserialize( $row['meta_value'] ?? '' );
			if ( is_array( $val ) ) {
				$schemas[ (string) $row['meta_key'] ] = $val;
			}
		}

		return $schemas;
	}

	public function get_post_schema_keys( int $post_id ): array {
		global $wpdb;

		$like = $wpdb->esc_like( 'rank_math_schema_' ) . '%';
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s LIMIT %d",
				$post_id,
				$like,
				50
			)
		);

		return is_array( $keys ) ? array_values( array_map( 'strval', $keys ) ) : [];
	}

	public function register_frontend_hooks(): void {}
}
