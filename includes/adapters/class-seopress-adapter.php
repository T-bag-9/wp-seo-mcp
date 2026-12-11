<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SEOPress_Adapter implements SEO_Adapter_Interface {

	private const META_MAP = [
		'title'         => '_seopress_titles_title',
		'description'   => '_seopress_titles_desc',
		'focus_keyword' => '_seopress_analysis_target_kw',
		'canonical'     => '_seopress_robots_canonical',
	];

	private const ROBOTS_MAP = [
		'noindex'      => '_seopress_robots_index',
		'nofollow'     => '_seopress_robots_follow',
		'noarchive'    => '_seopress_robots_archive',
		'nosnippet'    => '_seopress_robots_snippet',
		'noimageindex' => '_seopress_robots_imageindex',
	];

	private const SOCIAL_MAP = [
		'og_title'            => '_seopress_social_fb_title',
		'og_description'      => '_seopress_social_fb_desc',
		'og_image_id'         => '_seopress_social_fb_img_attachment_id',
		'og_image'            => '_seopress_social_fb_img',
		'twitter_title'       => '_seopress_social_twitter_title',
		'twitter_description' => '_seopress_social_twitter_desc',
	];

	public function get_provider_name(): string {
		return 'seopress';
	}

	public function get_supported_fields(): array {
		return array_keys( self::META_MAP );
	}

	public function get_capabilities(): array {
		return [
			'robots'             => true,
			'social'             => true,
			'taxonomy'           => true,
			'sitemap_exclusions' => false,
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
		$directives = [];
		foreach ( self::ROBOTS_MAP as $directive => $meta_key ) {
			if ( 'yes' === strtolower( trim( (string) get_post_meta( $post_id, $meta_key, true ) ) ) ) {
				$directives[] = $directive;
			}
		}
		return $directives;
	}

	public function update_robots( int $post_id, array $directives ): bool {
		$clean = array_values( array_unique( array_map( 'strval', $directives ) ) );

		foreach ( self::ROBOTS_MAP as $directive => $meta_key ) {
			if ( in_array( $directive, $clean, true ) ) {
				update_post_meta( $post_id, $meta_key, 'yes' );
			} else {
				delete_post_meta( $post_id, $meta_key );
			}
		}

		clean_post_cache( $post_id );
		return true;
	}

	public function get_social( int $post_id ): array {
		$out = [
			'og_title'             => '',
			'og_description'       => '',
			'og_image_id'          => '',
			'og_image'             => '',
			'twitter_title'        => '',
			'twitter_description'  => '',
			'twitter_use_facebook' => '',
		];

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

		$robots = [];
		foreach ( self::ROBOTS_MAP as $directive => $meta_key ) {
			if ( 'yes' === strtolower( trim( (string) get_term_meta( $term_id, $meta_key, true ) ) ) ) {
				$robots[] = $directive;
			}
		}

		return [
			'name'             => (string) $term->name,
			'slug'             => (string) $term->slug,
			'term_description' => (string) $term->description,
			'seo_title'        => (string) get_term_meta( $term_id, '_seopress_titles_title', true ),
			'seo_description'  => (string) get_term_meta( $term_id, '_seopress_titles_desc', true ),
			'robots'           => $robots,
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

		foreach ( [ 'seo_title' => '_seopress_titles_title', 'seo_description' => '_seopress_titles_desc' ] as $key => $meta_key ) {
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
			$clean = array_values( array_unique( array_map( 'strval', $payload['robots'] ) ) );
			foreach ( self::ROBOTS_MAP as $directive => $meta_key ) {
				if ( in_array( $directive, $clean, true ) ) {
					update_term_meta( $term_id, $meta_key, 'yes' );
				} else {
					delete_term_meta( $term_id, $meta_key );
				}
			}
		}

		if ( function_exists( 'clean_term_cache' ) ) {
			clean_term_cache( $term_id, $taxonomy );
		}

		return true;
	}

	public function get_sitemap_excluded_post_ids(): array {
		return [];
	}

	public function get_post_schemas( int $post_id ): array {
		$schemas = [];
		$raw     = maybe_unserialize( get_post_meta( $post_id, '_seopress_pro_schemas_manual', true ) );
		if ( is_array( $raw ) ) {
			foreach ( $raw as $idx => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$type = (string) ( $item['_seopress_pro_rich_snippets_type'] ?? $item['@type'] ?? '' );
				if ( '' !== $type ) {
					$schemas[ '_seopress_pro_schemas_manual:' . (string) $idx ] = [
						'@type'    => ucfirst( $type ),
						'metadata' => [
							'type'    => ucfirst( $type ),
							'dynamic' => true,
						],
					];
				}
			}
		}
		return $schemas;
	}

	public function get_post_schema_keys( int $post_id ): array {
		return ! empty( $this->get_post_schemas( $post_id ) ) ? [ '_seopress_pro_schemas_manual' ] : [];
	}

	public function register_frontend_hooks(): void {}
}
