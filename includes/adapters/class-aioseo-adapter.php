<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIOSEO_Adapter implements SEO_Adapter_Interface {

	private const MIRROR_POST_META = [
		'title'               => '_aioseo_title',
		'description'         => '_aioseo_description',
		'og_title'            => '_aioseo_og_title',
		'og_description'      => '_aioseo_og_description',
		'twitter_title'       => '_aioseo_twitter_title',
		'twitter_description' => '_aioseo_twitter_description',
	];

	private const ROBOTS_COL_MAP = [
		'noindex'      => 'robots_noindex',
		'nofollow'     => 'robots_nofollow',
		'noarchive'    => 'robots_noarchive',
		'nosnippet'    => 'robots_nosnippet',
		'noimageindex' => 'robots_noimageindex',
	];

	private ?bool $posts_table_exists = null;
	private ?bool $terms_table_exists = null;

	public function get_provider_name(): string {
		return 'aioseo';
	}

	public function get_supported_fields(): array {
		return [ 'title', 'description', 'focus_keyword', 'canonical' ];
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
		$row = $this->get_aioseo_post_row( $post_id );
		if ( null !== $row ) {
			return [
				'title'         => (string) ( $row['title'] ?? '' ),
				'description'   => (string) ( $row['description'] ?? '' ),
				'focus_keyword' => $this->extract_focus_keyphrase( (string) ( $row['keyphrases'] ?? '' ) ),
				'canonical'     => (string) ( $row['canonical_url'] ?? '' ),
			];
		}

		return [
			'title'         => (string) get_post_meta( $post_id, '_aioseo_title', true ),
			'description'   => (string) get_post_meta( $post_id, '_aioseo_description', true ),
			'focus_keyword' => (string) get_post_meta( $post_id, '_aioseo_keywords', true ),
			'canonical'     => (string) get_post_meta( $post_id, '_aioseo_canonical_url', true ),
		];
	}

	public function get_field( int $post_id, string $field ): string {
		$meta = $this->get_meta( $post_id );
		return (string) ( $meta[ $field ] ?? '' );
	}

	public function update_field( int $post_id, string $field, string $value ): bool {
		if ( ! in_array( $field, $this->get_supported_fields(), true ) ) {
			return false;
		}

		if ( $this->has_aioseo_posts_table() ) {
			$cols = [];
			if ( 'title' === $field ) {
				$cols['title'] = $value;
			} elseif ( 'description' === $field ) {
				$cols['description'] = $value;
			} elseif ( 'canonical' === $field ) {
				$cols['canonical_url'] = $value;
			} elseif ( 'focus_keyword' === $field ) {
				$row                = $this->get_aioseo_post_row( $post_id );
				$cols['keyphrases'] = $this->merge_focus_keyphrase( (string) ( $row['keyphrases'] ?? '' ), $value );
			}

			if ( ! $this->upsert_aioseo_post_row( $post_id, $cols ) ) {
				return false;
			}
		} else {
			$fallback_map = [
				'title'         => '_aioseo_title',
				'description'   => '_aioseo_description',
				'focus_keyword' => '_aioseo_keywords',
				'canonical'     => '_aioseo_canonical_url',
			];
			$this->sync_post_meta_key( $post_id, $fallback_map[ $field ], $value );
		}

		if ( isset( self::MIRROR_POST_META[ $field ] ) ) {
			$this->sync_post_meta_key( $post_id, self::MIRROR_POST_META[ $field ], $value );
		}

		clean_post_cache( $post_id );
		return true;
	}

	public function get_robots( int $post_id ): array {
		$row = $this->get_aioseo_post_row( $post_id );
		if ( null === $row ) {
			$raw = maybe_unserialize( get_post_meta( $post_id, '_aioseo_robots', true ) );
			return is_array( $raw ) ? array_values( array_map( 'strval', $raw ) ) : [];
		}

		if ( isset( $row['robots_default'] ) && 1 === (int) $row['robots_default'] ) {
			return [];
		}

		$directives = [];
		foreach ( self::ROBOTS_COL_MAP as $directive => $col ) {
			if ( ! empty( $row[ $col ] ) && 1 === (int) $row[ $col ] ) {
				$directives[] = $directive;
			}
		}

		return $directives;
	}

	public function update_robots( int $post_id, array $directives ): bool {
		$clean = array_values( array_unique( array_map( 'strval', $directives ) ) );

		if ( $this->has_aioseo_posts_table() ) {
			if ( empty( $clean ) ) {
				$cols = [ 'robots_default' => 1 ];
				foreach ( self::ROBOTS_COL_MAP as $col ) {
					$cols[ $col ] = 0;
				}
			} else {
				$cols = [ 'robots_default' => 0 ];
				foreach ( self::ROBOTS_COL_MAP as $directive => $col ) {
					$cols[ $col ] = in_array( $directive, $clean, true ) ? 1 : 0;
				}
			}

			if ( ! $this->upsert_aioseo_post_row( $post_id, $cols ) ) {
				return false;
			}
		} else {
			if ( empty( $clean ) ) {
				delete_post_meta( $post_id, '_aioseo_robots' );
			} else {
				update_post_meta( $post_id, '_aioseo_robots', $clean );
			}
		}

		clean_post_cache( $post_id );
		return true;
	}

	public function get_social( int $post_id ): array {
		$row = $this->get_aioseo_post_row( $post_id );
		if ( null !== $row ) {
			$use_og = '';
			if ( array_key_exists( 'twitter_use_og', $row ) && null !== $row['twitter_use_og'] ) {
				$use_og = ! empty( $row['twitter_use_og'] ) ? 'on' : 'off';
			}
			return [
				'og_title'             => (string) ( $row['og_title'] ?? '' ),
				'og_description'       => (string) ( $row['og_description'] ?? '' ),
				'og_image_id'          => '',
				'og_image'             => (string) ( $row['og_image_custom_url'] ?? '' ),
				'twitter_title'        => (string) ( $row['twitter_title'] ?? '' ),
				'twitter_description'  => (string) ( $row['twitter_description'] ?? '' ),
				'twitter_use_facebook' => $use_og,
			];
		}

		return [
			'og_title'             => (string) get_post_meta( $post_id, '_aioseo_og_title', true ),
			'og_description'       => (string) get_post_meta( $post_id, '_aioseo_og_description', true ),
			'og_image_id'          => '',
			'og_image'             => '',
			'twitter_title'        => (string) get_post_meta( $post_id, '_aioseo_twitter_title', true ),
			'twitter_description'  => (string) get_post_meta( $post_id, '_aioseo_twitter_description', true ),
			'twitter_use_facebook' => '',
		];
	}

	public function update_social( int $post_id, array $payload ): bool {
		$cols = [];
		if ( array_key_exists( 'og_title', $payload ) ) {
			$cols['og_title'] = (string) $payload['og_title'];
		}
		if ( array_key_exists( 'og_description', $payload ) ) {
			$cols['og_description'] = (string) $payload['og_description'];
		}
		if ( array_key_exists( 'og_image', $payload ) ) {
			$img                         = (string) $payload['og_image'];
			$cols['og_image_custom_url'] = $img;
			if ( '' !== $img ) {
				$cols['og_image_type'] = 'custom_image';
			}
		}
		if ( array_key_exists( 'twitter_title', $payload ) ) {
			$cols['twitter_title'] = (string) $payload['twitter_title'];
		}
		if ( array_key_exists( 'twitter_description', $payload ) ) {
			$cols['twitter_description'] = (string) $payload['twitter_description'];
		}
		if ( array_key_exists( 'twitter_use_facebook', $payload ) ) {
			$cols['twitter_use_og'] = 'on' === (string) $payload['twitter_use_facebook'] ? 1 : 0;
		}

		if ( ! empty( $cols ) && $this->has_aioseo_posts_table() ) {
			if ( ! $this->upsert_aioseo_post_row( $post_id, $cols ) ) {
				return false;
			}
		}

		foreach ( [ 'og_title', 'og_description', 'twitter_title', 'twitter_description' ] as $mirror_key ) {
			if ( array_key_exists( $mirror_key, $payload ) ) {
				$this->sync_post_meta_key( $post_id, self::MIRROR_POST_META[ $mirror_key ], (string) $payload[ $mirror_key ] );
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

		$row = $this->get_aioseo_term_row( $term_id );
		if ( null !== $row ) {
			$robots = [];
			if ( empty( $row['robots_default'] ) ) {
				foreach ( self::ROBOTS_COL_MAP as $directive => $col ) {
					if ( ! empty( $row[ $col ] ) && 1 === (int) $row[ $col ] ) {
						$robots[] = $directive;
					}
				}
			}

			return [
				'name'             => (string) $term->name,
				'slug'             => (string) $term->slug,
				'term_description' => (string) $term->description,
				'seo_title'        => (string) ( $row['title'] ?? '' ),
				'seo_description'  => (string) ( $row['description'] ?? '' ),
				'robots'           => $robots,
			];
		}

		$raw_robots = maybe_unserialize( get_term_meta( $term_id, '_aioseo_robots', true ) );
		return [
			'name'             => (string) $term->name,
			'slug'             => (string) $term->slug,
			'term_description' => (string) $term->description,
			'seo_title'        => (string) get_term_meta( $term_id, '_aioseo_title', true ),
			'seo_description'  => (string) get_term_meta( $term_id, '_aioseo_description', true ),
			'robots'           => is_array( $raw_robots ) ? array_values( array_map( 'strval', $raw_robots ) ) : [],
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

		if ( $this->has_aioseo_terms_table() ) {
			$cols = [];
			if ( array_key_exists( 'seo_title', $payload ) ) {
				$cols['title'] = (string) $payload['seo_title'];
			}
			if ( array_key_exists( 'seo_description', $payload ) ) {
				$cols['description'] = (string) $payload['seo_description'];
			}
			if ( array_key_exists( 'robots', $payload ) && is_array( $payload['robots'] ) ) {
				$clean = array_values( array_unique( array_map( 'strval', $payload['robots'] ) ) );
				if ( empty( $clean ) ) {
					$cols['robots_default'] = 1;
					foreach ( self::ROBOTS_COL_MAP as $col ) {
						$cols[ $col ] = 0;
					}
				} else {
					$cols['robots_default'] = 0;
					foreach ( self::ROBOTS_COL_MAP as $directive => $col ) {
						$cols[ $col ] = in_array( $directive, $clean, true ) ? 1 : 0;
					}
				}
			}

			if ( ! empty( $cols ) && ! $this->upsert_aioseo_term_row( $term_id, $cols ) ) {
				return false;
			}
		} else {
			foreach ( [ 'seo_title' => '_aioseo_title', 'seo_description' => '_aioseo_description' ] as $key => $meta_key ) {
				if ( array_key_exists( $key, $payload ) ) {
					$val = (string) $payload[ $key ];
					if ( '' === $val ) {
						delete_term_meta( $term_id, $meta_key );
					} else {
						update_term_meta( $term_id, $meta_key, wp_slash( $val ) );
					}
				}
			}
			if ( array_key_exists( 'robots', $payload ) && is_array( $payload['robots'] ) ) {
				$clean = array_values( array_map( 'strval', $payload['robots'] ) );
				if ( empty( $clean ) ) {
					delete_term_meta( $term_id, '_aioseo_robots' );
				} else {
					update_term_meta( $term_id, '_aioseo_robots', $clean );
				}
			}
		}

		if ( function_exists( 'clean_term_cache' ) ) {
			clean_term_cache( $term_id, $taxonomy );
		}

		return true;
	}

	public function get_sitemap_excluded_post_ids(): array {
		$raw = get_option( 'aioseo_options', '' );
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );
		} elseif ( is_array( $raw ) ) {
			$decoded = $raw;
		} else {
			return [];
		}

		$excluded = $decoded['sitemap']['general']['advancedSettings']['excludePosts'] ?? [];
		if ( ! is_array( $excluded ) ) {
			return [];
		}

		$ids = [];
		foreach ( $excluded as $item ) {
			if ( is_array( $item ) && isset( $item['value'] ) && is_numeric( $item['value'] ) ) {
				$ids[] = (int) $item['value'];
			} elseif ( is_numeric( $item ) ) {
				$ids[] = (int) $item;
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	public function get_post_schemas( int $post_id ): array {
		$row = $this->get_aioseo_post_row( $post_id );
		if ( null === $row || empty( $row['schema_type'] ) ) {
			return [];
		}

		$type = trim( (string) $row['schema_type'] );
		if ( '' === $type || 'default' === strtolower( $type ) || 'none' === strtolower( $type ) ) {
			return [];
		}

		return [
			'aioseo:schema_type' => [
				'@type'    => $type,
				'metadata' => [
					'type'    => $type,
					'dynamic' => true,
				],
			],
		];
	}

	public function get_post_schema_keys( int $post_id ): array {
		return array_keys( $this->get_post_schemas( $post_id ) );
	}

	public function register_frontend_hooks(): void {}

	private function has_aioseo_posts_table(): bool {
		if ( null !== $this->posts_table_exists ) {
			return $this->posts_table_exists;
		}
		global $wpdb;
		$table                    = $wpdb->prefix . 'aioseo_posts';
		$this->posts_table_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		return $this->posts_table_exists;
	}

	private function has_aioseo_terms_table(): bool {
		if ( null !== $this->terms_table_exists ) {
			return $this->terms_table_exists;
		}
		global $wpdb;
		$table                    = $wpdb->prefix . 'aioseo_terms';
		$this->terms_table_exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		return $this->terms_table_exists;
	}

	private function get_aioseo_post_row( int $post_id ): ?array {
		if ( ! $this->has_aioseo_posts_table() ) {
			return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_posts';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	private function upsert_aioseo_post_row( int $post_id, array $cols ): bool {
		global $wpdb;
		$table           = $wpdb->prefix . 'aioseo_posts';
		$now             = gmdate( 'Y-m-d H:i:s' );
		$existing        = $this->get_aioseo_post_row( $post_id );
		$cols['updated'] = $now;

		if ( null !== $existing ) {
			$res = $wpdb->update( $table, $cols, [ 'post_id' => $post_id ] );
			return false !== $res;
		}

		$cols['post_id'] = $post_id;
		$cols['created'] = $now;
		$res             = $wpdb->insert( $table, $cols );
		return false !== $res;
	}

	private function get_aioseo_term_row( int $term_id ): ?array {
		if ( ! $this->has_aioseo_terms_table() ) {
			return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_terms';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE term_id = %d LIMIT 1", $term_id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	private function upsert_aioseo_term_row( int $term_id, array $cols ): bool {
		global $wpdb;
		$table           = $wpdb->prefix . 'aioseo_terms';
		$now             = gmdate( 'Y-m-d H:i:s' );
		$existing        = $this->get_aioseo_term_row( $term_id );
		$cols['updated'] = $now;

		if ( null !== $existing ) {
			$res = $wpdb->update( $table, $cols, [ 'term_id' => $term_id ] );
			return false !== $res;
		}

		$cols['term_id'] = $term_id;
		$cols['created'] = $now;
		$res             = $wpdb->insert( $table, $cols );
		return false !== $res;
	}

	private function extract_focus_keyphrase( string $raw_json ): string {
		if ( '' === trim( $raw_json ) ) {
			return '';
		}
		$decoded = json_decode( $raw_json, true );
		if ( is_array( $decoded ) && isset( $decoded['focus']['keyphrase'] ) && is_string( $decoded['focus']['keyphrase'] ) ) {
			return $decoded['focus']['keyphrase'];
		}
		return '';
	}

	private function merge_focus_keyphrase( string $raw_json, string $focus_keyword ): string {
		$decoded = '' !== trim( $raw_json ) ? json_decode( $raw_json, true ) : [];
		if ( ! is_array( $decoded ) ) {
			$decoded = [];
		}
		if ( ! isset( $decoded['focus'] ) || ! is_array( $decoded['focus'] ) ) {
			$decoded['focus'] = [];
		}
		$decoded['focus']['keyphrase'] = $focus_keyword;

		return (string) wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	private function sync_post_meta_key( int $post_id, string $meta_key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $meta_key );
		} else {
			update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
		}
	}
}
