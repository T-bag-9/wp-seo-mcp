<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Yoast_Adapter implements SEO_Adapter_Interface {

	private const META_MAP = [
		'title'         => '_yoast_wpseo_title',
		'description'   => '_yoast_wpseo_metadesc',
		'focus_keyword' => '_yoast_wpseo_focuskw',
		'canonical'     => '_yoast_wpseo_canonical',
	];

	private const SOCIAL_MAP = [
		'og_title'            => '_yoast_wpseo_opengraph-title',
		'og_description'      => '_yoast_wpseo_opengraph-description',
		'og_image_id'         => '_yoast_wpseo_opengraph-image-id',
		'og_image'            => '_yoast_wpseo_opengraph-image',
		'twitter_title'       => '_yoast_wpseo_twitter-title',
		'twitter_description' => '_yoast_wpseo_twitter-description',
	];

	private const ADV_ROBOTS = [ 'noarchive', 'nosnippet', 'noimageindex' ];

	public function get_provider_name(): string {
		return 'yoast';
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
			$this->sync_post_indexable( $post_id );
			return true;
		}

		$ok = false !== update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
		if ( $ok ) {
			clean_post_cache( $post_id );
			$this->sync_post_indexable( $post_id );
		}
		return $ok;
	}

	public function get_robots( int $post_id ): array {
		$directives = [];

		$noindex = (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
		if ( '1' === $noindex ) {
			$directives[] = 'noindex';
		} elseif ( '2' === $noindex ) {
			$directives[] = 'index';
		}

		$nofollow = (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true );
		if ( '1' === $nofollow ) {
			$directives[] = 'nofollow';
		}

		$adv_raw = (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv', true );
		if ( '' !== trim( $adv_raw ) && 'none' !== trim( $adv_raw ) ) {
			foreach ( explode( ',', $adv_raw ) as $part ) {
				$clean = sanitize_key( trim( $part ) );
				if ( in_array( $clean, self::ADV_ROBOTS, true ) && ! in_array( $clean, $directives, true ) ) {
					$directives[] = $clean;
				}
			}
		}

		return $directives;
	}

	public function update_robots( int $post_id, array $directives ): bool {
		$clean = array_values( array_unique( array_map( 'strval', $directives ) ) );

		if ( empty( $clean ) ) {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex' );
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow' );
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv' );
			clean_post_cache( $post_id );
			$this->sync_post_indexable( $post_id );
			return true;
		}

		if ( in_array( 'noindex', $clean, true ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
		} elseif ( in_array( 'index', $clean, true ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '2' );
		} else {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex' );
		}

		if ( in_array( 'nofollow', $clean, true ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', '1' );
		} else {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow' );
		}

		$adv = array_values( array_intersect( $clean, self::ADV_ROBOTS ) );
		if ( ! empty( $adv ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv', implode( ',', $adv ) );
		} else {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv' );
		}

		clean_post_cache( $post_id );
		$this->sync_post_indexable( $post_id );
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
		$this->sync_post_indexable( $post_id );
		return true;
	}

	public function get_term_seo( int $term_id, string $taxonomy ): ?array {
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return null;
		}

		$all_meta  = get_option( 'wpseo_taxonomy_meta', [] );
		$term_meta = ( is_array( $all_meta ) && isset( $all_meta[ $taxonomy ][ $term_id ] ) && is_array( $all_meta[ $taxonomy ][ $term_id ] ) )
			? $all_meta[ $taxonomy ][ $term_id ]
			: [];

		$noindex = (string) ( $term_meta['wpseo_noindex'] ?? '' );
		$robots  = [];
		if ( 'noindex' === $noindex ) {
			$robots = [ 'noindex' ];
		} elseif ( 'index' === $noindex ) {
			$robots = [ 'index' ];
		}

		return [
			'name'             => (string) $term->name,
			'slug'             => (string) $term->slug,
			'term_description' => (string) $term->description,
			'seo_title'        => (string) ( $term_meta['wpseo_title'] ?? '' ),
			'seo_description'  => (string) ( $term_meta['wpseo_desc'] ?? '' ),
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

		$all_meta = get_option( 'wpseo_taxonomy_meta', [] );
		if ( ! is_array( $all_meta ) ) {
			$all_meta = [];
		}
		if ( ! isset( $all_meta[ $taxonomy ] ) || ! is_array( $all_meta[ $taxonomy ] ) ) {
			$all_meta[ $taxonomy ] = [];
		}
		$term_meta = isset( $all_meta[ $taxonomy ][ $term_id ] ) && is_array( $all_meta[ $taxonomy ][ $term_id ] )
			? $all_meta[ $taxonomy ][ $term_id ]
			: [];

		if ( array_key_exists( 'seo_title', $payload ) ) {
			$val = (string) $payload['seo_title'];
			if ( '' === $val ) {
				unset( $term_meta['wpseo_title'] );
			} else {
				$term_meta['wpseo_title'] = $val;
			}
		}

		if ( array_key_exists( 'seo_description', $payload ) ) {
			$val = (string) $payload['seo_description'];
			if ( '' === $val ) {
				unset( $term_meta['wpseo_desc'] );
			} else {
				$term_meta['wpseo_desc'] = $val;
			}
		}

		if ( array_key_exists( 'robots', $payload ) && is_array( $payload['robots'] ) ) {
			$r = array_values( array_map( 'strval', $payload['robots'] ) );
			if ( in_array( 'noindex', $r, true ) ) {
				$term_meta['wpseo_noindex'] = 'noindex';
			} elseif ( in_array( 'index', $r, true ) ) {
				$term_meta['wpseo_noindex'] = 'index';
			} else {
				unset( $term_meta['wpseo_noindex'] );
			}
		}

		if ( empty( $term_meta ) ) {
			unset( $all_meta[ $taxonomy ][ $term_id ] );
		} else {
			$all_meta[ $taxonomy ][ $term_id ] = $term_meta;
		}

		update_option( 'wpseo_taxonomy_meta', $all_meta );

		if ( function_exists( 'clean_term_cache' ) ) {
			clean_term_cache( $term_id, $taxonomy );
		}
		$this->sync_term_indexable( $term_id, $taxonomy );

		return true;
	}

	public function get_sitemap_excluded_post_ids(): array {
		$xml_opts = get_option( 'wpseo_xml', [] );
		if ( ! is_array( $xml_opts ) ) {
			return [];
		}

		$raw = $xml_opts['excluded-posts'] ?? '';
		if ( is_array( $raw ) ) {
			return array_values( array_filter( array_map( 'intval', $raw ) ) );
		}
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			return array_values( array_filter( array_map( 'intval', explode( ',', $raw ) ) ) );
		}
		return [];
	}

	public function get_post_schemas( int $post_id ): array {
		$schemas = [];

		$page_type = trim( (string) get_post_meta( $post_id, '_yoast_wpseo_schema_page_type', true ) );
		if ( '' !== $page_type && 'default' !== strtolower( $page_type ) && 'none' !== strtolower( $page_type ) ) {
			$schemas['_yoast_wpseo_schema_page_type'] = [
				'@type'    => $page_type,
				'metadata' => [
					'type'    => $page_type,
					'dynamic' => true,
				],
			];
		}

		$article_type = trim( (string) get_post_meta( $post_id, '_yoast_wpseo_schema_article_type', true ) );
		if ( '' !== $article_type && 'default' !== strtolower( $article_type ) && 'none' !== strtolower( $article_type ) ) {
			$schemas['_yoast_wpseo_schema_article_type'] = [
				'@type'    => $article_type,
				'metadata' => [
					'type'    => $article_type,
					'dynamic' => true,
				],
			];
		}

		return $schemas;
	}

	public function get_post_schema_keys( int $post_id ): array {
		return array_keys( $this->get_post_schemas( $post_id ) );
	}

	public function register_frontend_hooks(): void {}

	/**
	 * همگام‌سازی Indexable پست در Yoast SEO v14+ از طریق سرویس‌های رسمی YoastSEO() (بدون نوشتن مستقیم SQL).
	 */
	public function sync_post_indexable( int $post_id ): bool {
		if ( $post_id <= 0 || ! function_exists( 'YoastSEO' ) ) {
			return false;
		}

		return $this->sync_indexable_object(
			$post_id,
			'post',
			'\\Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Post_Watcher'
		);
	}

	/**
	 * همگام‌سازی Indexable ترم تاکسونومی در Yoast SEO v14+ از طریق سرویس‌های رسمی YoastSEO().
	 */
	public function sync_term_indexable( int $term_id, string $taxonomy = '' ): bool {
		if ( $term_id <= 0 || ! function_exists( 'YoastSEO' ) ) {
			return false;
		}

		return $this->sync_indexable_object(
			$term_id,
			'term',
			'\\Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Term_Watcher'
		);
	}

	private function sync_indexable_object( int $object_id, string $object_type, string $watcher_class ): bool {
		try {
			$yoast = \YoastSEO();
			if ( ! is_object( $yoast ) || ! isset( $yoast->classes ) || ! is_object( $yoast->classes ) || ! method_exists( $yoast->classes, 'get' ) ) {
				return false;
			}

			// ۱. مسیر رسمی اصلی: Watcher اختصاصی Yoast برای بازسازی کامل Indexable.
			if ( class_exists( $watcher_class ) ) {
				$watcher = $yoast->classes->get( $watcher_class );
				if ( is_object( $watcher ) && method_exists( $watcher, 'build_indexable' ) ) {
					$watcher->build_indexable( $object_id );
					return true;
				}
			}

			// ۲. مسیر رسمی جایگزین: Indexable_Repository + Indexable_Builder در صورت نبود Watcher.
			$repo_class    = '\\Yoast\\WP\\SEO\\Repositories\\Indexable_Repository';
			$builder_class = '\\Yoast\\WP\\SEO\\Builders\\Indexable_Builder';
			if ( class_exists( $repo_class ) && class_exists( $builder_class ) ) {
				$repo    = $yoast->classes->get( $repo_class );
				$builder = $yoast->classes->get( $builder_class );
				if (
					is_object( $repo ) && method_exists( $repo, 'find_by_id_and_type' )
					&& is_object( $builder ) && method_exists( $builder, 'build_for_id_and_type' )
				) {
					$existing = $repo->find_by_id_and_type( $object_id, $object_type, false );
					$builder->build_for_id_and_type( $object_id, $object_type, $existing ?: null );
					return true;
				}
			}
		} catch ( \Throwable $e ) {
			// همگام‌سازی Indexable هرگز نباید عملیات ذخیره متا را دچار خطای Fatal کند.
			return false;
		}

		return false;
	}
}
