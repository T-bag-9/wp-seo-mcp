<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Native_Adapter implements SEO_Adapter_Interface {

	private const META_MAP = [
		'title'         => '_wp_seo_mcp_title',
		'description'   => '_wp_seo_mcp_description',
		'focus_keyword' => '_wp_seo_mcp_focus_keyword',
		'canonical'     => '_wp_seo_mcp_canonical',
	];

	private const SOCIAL_MAP = [
		'og_title'             => '_wp_seo_mcp_og_title',
		'og_description'       => '_wp_seo_mcp_og_description',
		'og_image_id'          => '_wp_seo_mcp_og_image_id',
		'og_image'             => '_wp_seo_mcp_og_image',
		'twitter_title'        => '_wp_seo_mcp_twitter_title',
		'twitter_description'  => '_wp_seo_mcp_twitter_description',
		'twitter_use_facebook' => '_wp_seo_mcp_twitter_use_facebook',
	];

	public function get_provider_name(): string {
		return 'native';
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
		$raw = maybe_unserialize( get_post_meta( $post_id, '_wp_seo_mcp_robots', true ) );
		return is_array( $raw ) ? array_values( array_map( 'strval', $raw ) ) : [];
	}

	public function update_robots( int $post_id, array $directives ): bool {
		$clean = array_values( array_map( 'strval', $directives ) );
		if ( empty( $clean ) ) {
			delete_post_meta( $post_id, '_wp_seo_mcp_robots' );
			clean_post_cache( $post_id );
			return true;
		}

		$current = $this->get_robots( $post_id );
		if ( $current === $clean ) {
			return true;
		}

		$saved = update_post_meta( $post_id, '_wp_seo_mcp_robots', $clean );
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

		$robots_raw = maybe_unserialize( get_term_meta( $term_id, '_wp_seo_mcp_robots', true ) );
		return [
			'name'             => (string) $term->name,
			'slug'             => (string) $term->slug,
			'term_description' => (string) $term->description,
			'seo_title'        => (string) get_term_meta( $term_id, '_wp_seo_mcp_title', true ),
			'seo_description'  => (string) get_term_meta( $term_id, '_wp_seo_mcp_description', true ),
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

		foreach ( [ 'seo_title' => '_wp_seo_mcp_title', 'seo_description' => '_wp_seo_mcp_description' ] as $key => $meta_key ) {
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
				delete_term_meta( $term_id, '_wp_seo_mcp_robots' );
			} else {
				update_term_meta( $term_id, '_wp_seo_mcp_robots', $clean_robots );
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
		$overrides = Schema_Runtime::get_overrides( $post_id );
		$schemas   = [];
		if ( ! empty( $overrides['entities'] ) && is_array( $overrides['entities'] ) ) {
			foreach ( $overrides['entities'] as $k => $entity ) {
				if ( is_array( $entity ) ) {
					$schemas[ Schema_Runtime::META_KEY . ':' . (string) $k ] = $entity;
				}
			}
		}
		return $schemas;
	}

	public function get_post_schema_keys( int $post_id ): array {
		$overrides = Schema_Runtime::get_overrides( $post_id );
		if ( ! empty( $overrides['entities'] ) || ! empty( $overrides['disabled_types'] ) || ! empty( $overrides['disabled_ids'] ) ) {
			return [ Schema_Runtime::META_KEY ];
		}
		return [];
	}

	public function register_frontend_hooks(): void {
		add_filter( 'pre_get_document_title', [ $this, 'filter_document_title' ], 20 );
		add_filter( 'wp_robots', [ $this, 'filter_wp_robots' ], 20 );
		add_filter( 'get_canonical_url', [ $this, 'filter_canonical_url' ], 20, 2 );
		add_action( 'wp_head', [ $this, 'render_head_tags' ], 2 );
	}

	/**
	 * @param mixed $post
	 */
	public function filter_canonical_url( string $canonical_url, $post = null ): string {
		$post_id = 0;
		if ( is_object( $post ) && isset( $post->ID ) ) {
			$post_id = (int) $post->ID;
		} elseif ( is_numeric( $post ) && (int) $post > 0 ) {
			$post_id = (int) $post;
		} elseif ( function_exists( 'get_queried_object_id' ) ) {
			$post_id = (int) get_queried_object_id();
		}

		if ( $post_id > 0 ) {
			$custom = trim( $this->get_field( $post_id, 'canonical' ) );
			if ( '' !== $custom ) {
				return $custom;
			}
		}

		return $canonical_url;
	}

	public function filter_document_title( string $title ): string {
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id > 0 ) {
				$custom = trim( $this->get_field( $post_id, 'title' ) );
				if ( '' !== $custom ) {
					return $custom;
				}
			}
		} elseif ( function_exists( 'get_queried_object' ) && ( ( function_exists( 'is_category' ) && is_category() ) || ( function_exists( 'is_tag' ) && is_tag() ) || ( function_exists( 'is_tax' ) && is_tax() ) ) ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				$custom = trim( (string) get_term_meta( $term->term_id, '_wp_seo_mcp_title', true ) );
				if ( '' !== $custom ) {
					return $custom;
				}
			}
		}

		return $title;
	}

	public function filter_wp_robots( array $robots ): array {
		$directives = [];

		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id > 0 ) {
				$directives = $this->get_robots( $post_id );
			}
		} elseif ( function_exists( 'get_queried_object' ) && ( ( function_exists( 'is_category' ) && is_category() ) || ( function_exists( 'is_tag' ) && is_tag() ) || ( function_exists( 'is_tax' ) && is_tax() ) ) ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				$raw        = maybe_unserialize( get_term_meta( $term->term_id, '_wp_seo_mcp_robots', true ) );
				$directives = is_array( $raw ) ? array_values( array_map( 'strval', $raw ) ) : [];
			}
		}

		if ( empty( $directives ) ) {
			return $robots;
		}

		if ( in_array( 'noindex', $directives, true ) ) {
			$robots['noindex'] = true;
			unset( $robots['index'] );
		} elseif ( in_array( 'index', $directives, true ) ) {
			$robots['index'] = true;
			unset( $robots['noindex'] );
		}

		if ( in_array( 'nofollow', $directives, true ) ) {
			$robots['nofollow'] = true;
			unset( $robots['follow'] );
		} elseif ( in_array( 'follow', $directives, true ) ) {
			$robots['follow'] = true;
			unset( $robots['nofollow'] );
		}

		foreach ( [ 'noarchive', 'nosnippet', 'noimageindex' ] as $flag ) {
			if ( in_array( $flag, $directives, true ) ) {
				$robots[ $flag ] = true;
			}
		}

		return $robots;
	}

	public function render_head_tags(): void {
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id <= 0 ) {
				return;
			}

			$meta   = $this->get_meta( $post_id );
			$social = $this->get_social( $post_id );

			if ( '' !== $meta['description'] ) {
				echo '<meta name="description" content="' . esc_attr( $meta['description'] ) . "\" />\n";
			}
			if ( '' !== $meta['canonical'] && ( ! function_exists( 'has_action' ) || ! has_action( 'wp_head', 'rel_canonical' ) ) ) {
				echo '<link rel="canonical" href="' . esc_url( $meta['canonical'] ) . "\" />\n";
			}

			$og_tags = [
				'og:title'       => $social['og_title'],
				'og:description' => $social['og_description'],
				'og:image'       => $social['og_image'],
			];
			foreach ( $og_tags as $prop => $val ) {
				if ( '' !== $val ) {
					$escaped = 'og:image' === $prop ? esc_url( $val ) : esc_attr( $val );
					echo '<meta property="' . esc_attr( $prop ) . '" content="' . $escaped . "\" />\n";
				}
			}

			$tw_title = '' !== $social['twitter_title']
				? $social['twitter_title']
				: ( 'on' === $social['twitter_use_facebook'] ? $social['og_title'] : '' );
			$tw_desc  = '' !== $social['twitter_description']
				? $social['twitter_description']
				: ( 'on' === $social['twitter_use_facebook'] ? $social['og_description'] : '' );

			if ( '' !== $tw_title ) {
				echo '<meta name="twitter:title" content="' . esc_attr( $tw_title ) . "\" />\n";
			}
			if ( '' !== $tw_desc ) {
				echo '<meta name="twitter:description" content="' . esc_attr( $tw_desc ) . "\" />\n";
			}
			return;
		}

		if ( function_exists( 'get_queried_object' ) && ( ( function_exists( 'is_category' ) && is_category() ) || ( function_exists( 'is_tag' ) && is_tag() ) || ( function_exists( 'is_tax' ) && is_tax() ) ) ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				$desc = trim( (string) get_term_meta( $term->term_id, '_wp_seo_mcp_description', true ) );
				if ( '' !== $desc ) {
					echo '<meta name="description" content="' . esc_attr( $desc ) . "\" />\n";
				}
			}
		}
	}

	/**
	 * تشخیص تمام افزونه‌های سئوی فعال به‌صورت هم‌زمان (بدون کوئری دیتابیس).
	 *
	 * @return string[]
	 */
	public static function get_detected_seo_plugins(): array {
		$detected = [];

		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			$detected[] = 'rankmath';
		}

		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) ) {
			$detected[] = 'yoast';
		}

		if ( defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' ) ) {
			$detected[] = 'seopress';
		}

		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			$detected[] = 'aioseo';
		}

		return $detected;
	}

	public static function detect_active_adapter(): SEO_Adapter_Interface {
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return new RankMath_Adapter();
		}

		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) ) {
			return new Yoast_Adapter();
		}

		if ( defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_init' ) ) {
			return new SEOPress_Adapter();
		}

		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			return new AIOSEO_Adapter();
		}

		return new self();
	}
}
