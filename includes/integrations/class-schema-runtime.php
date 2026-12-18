<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schema_Runtime {

	public const META_KEY = '_wp_seo_mcp_schema_overrides';

	private const PROTECTED_TYPES = [
		'WebSite',
		'Organization',
		'EducationalOrganization',
	];

	private string $provider;

	public function __construct( string $provider = 'rankmath' ) {
		$this->provider = sanitize_key( $provider );
	}

	public function register(): void {
		if ( 'rankmath' === $this->provider ) {
			add_filter( 'rank_math/json_ld', [ $this, 'filter_json_ld' ], 99, 2 );
		} elseif ( 'yoast' === $this->provider ) {
			add_filter( 'wpseo_schema_graph', [ $this, 'filter_indexed_graph' ], 99, 2 );
		} elseif ( 'seopress' === $this->provider ) {
			add_filter( 'seopress_json_schema_generator_get_jsons', [ $this, 'filter_seopress_jsons' ], 99, 1 );
		} elseif ( 'aioseo' === $this->provider ) {
			add_filter( 'aioseo_schema_output', [ $this, 'filter_indexed_graph' ], 99, 1 );
		} elseif ( 'native' === $this->provider ) {
			add_action( 'wp_head', [ $this, 'render_native_json_ld' ], 5 );
		}
	}

	/**
	 * اعمال overrideهای اسکیما روی خروجی JSON-LD آرایه لیستی (Yoast و AIOSEO) در صفحات تکی.
	 *
	 * @param mixed $graph
	 * @param mixed $context
	 * @return mixed
	 */
	public function filter_indexed_graph( $graph, $context = null ) {
		$filtered = $this->filter_json_ld( $graph, $context );
		return is_array( $filtered ) ? array_values( $filtered ) : $filtered;
	}

	/**
	 * Wrapper سازگار برای فراخوانی‌های قدیمی Yoast.
	 *
	 * @param mixed $graph
	 * @param mixed $context
	 * @return mixed
	 */
	public function filter_yoast_graph( $graph, $context = null ) {
		return $this->filter_indexed_graph( $graph, $context );
	}

	/**
	 * اعمال overrideهای اسکیما روی خروجی SEOPress (آرایه PHP، رشته‌های JSON خام یا تگ‌های <script>).
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	public function filter_seopress_jsons( $data ) {
		try {
			if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
				return $data;
			}

			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id <= 0 || ! is_array( $data ) ) {
				return $data;
			}

			$overrides = self::get_overrides( $post_id );
			if ( empty( $overrides['disabled_types'] ) && empty( $overrides['disabled_ids'] ) && empty( $overrides['entities'] ) && empty( $overrides['text_patches'] ) ) {
				return $data;
			}

			$disabled_types = array_values( array_filter( array_map( 'strval', (array) ( $overrides['disabled_types'] ?? [] ) ) ) );
			$disabled_ids   = array_values( array_filter( array_map( 'strval', (array) ( $overrides['disabled_ids'] ?? [] ) ) ) );
			$text_patches   = is_array( $overrides['text_patches'] ?? null ) ? $overrides['text_patches'] : [];

			$has_script_strings = false;
			$has_json_strings   = false;

			foreach ( $data as $key => $item ) {
				if ( is_array( $item ) ) {
					if ( ! $this->is_protected_node( $item ) && ( $this->matches_disabled_type( $item, $disabled_types ) || $this->matches_disabled_id( $item, $disabled_ids ) ) ) {
						unset( $data[ $key ] );
						continue;
					}
					if ( ! empty( $text_patches ) ) {
						$this->apply_text_patches_to_node( $data[ $key ], $text_patches );
					}
					continue;
				}

				if ( ! is_string( $item ) ) {
					continue;
				}

				$script_open  = '';
				$script_close = '';
				$json_str     = trim( $item );
				$is_script    = false;

				if ( preg_match( '/^(\s*<script\b[^>]*>)(.*?)(<\/script>\s*)$/is', $item, $m ) ) {
					$is_script          = true;
					$has_script_strings = true;
					$script_open        = $m[1];
					$json_str           = trim( $m[2] );
					$script_close       = $m[3];
				}

				$decoded = json_decode( $json_str, true );
				if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
					continue;
				}

				if ( ! $is_script ) {
					$has_json_strings = true;
				}

				if ( isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) ) {
					$graph_changed = false;
					foreach ( $decoded['@graph'] as $g_key => $g_node ) {
						if ( ! is_array( $g_node ) ) {
							continue;
						}
						if ( ! $this->is_protected_node( $g_node ) && ( $this->matches_disabled_type( $g_node, $disabled_types ) || $this->matches_disabled_id( $g_node, $disabled_ids ) ) ) {
							unset( $decoded['@graph'][ $g_key ] );
							$graph_changed = true;
							continue;
						}
						if ( ! empty( $text_patches ) && $this->apply_text_patches_to_node( $decoded['@graph'][ $g_key ], $text_patches ) ) {
							$graph_changed = true;
						}
					}
					if ( $graph_changed ) {
						$decoded['@graph'] = array_values( $decoded['@graph'] );
						if ( empty( $decoded['@graph'] ) ) {
							unset( $data[ $key ] );
						} else {
							$re_encoded = wp_json_encode( $decoded, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
							if ( is_string( $re_encoded ) && '' !== $re_encoded ) {
								$data[ $key ] = $is_script ? ( $script_open . $re_encoded . $script_close ) : $re_encoded;
							}
						}
					}
					continue;
				}

				if ( ! $this->is_protected_node( $decoded ) && ( $this->matches_disabled_type( $decoded, $disabled_types ) || $this->matches_disabled_id( $decoded, $disabled_ids ) ) ) {
					unset( $data[ $key ] );
					continue;
				}

				if ( ! empty( $text_patches ) && $this->apply_text_patches_to_node( $decoded, $text_patches ) ) {
					$re_encoded = wp_json_encode( $decoded, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					if ( is_string( $re_encoded ) && '' !== $re_encoded ) {
						$data[ $key ] = $is_script ? ( $script_open . $re_encoded . $script_close ) : $re_encoded;
					}
				}
			}

			if ( ! empty( $overrides['entities'] ) && is_array( $overrides['entities'] ) ) {
				$existing_types = $this->collect_existing_graph_types( $data );
				foreach ( $overrides['entities'] as $entity_key => $entity ) {
					if ( ! is_array( $entity ) || empty( $entity['@type'] ) ) {
						continue;
					}
					$allow_dup = ! empty( $entity['_allow_duplicate'] );
					unset( $entity['_allow_duplicate'] );
					if ( ! $allow_dup && $this->has_conflicting_type( $entity, $existing_types ) ) {
						continue;
					}
					$safe_key = 'wp_seo_mcp_' . sanitize_key( (string) $entity_key );

					if ( $has_script_strings || $has_json_strings ) {
						$payload = $entity;
						if ( empty( $payload['@context'] ) ) {
							$payload = array_merge( [ '@context' => 'https://schema.org' ], $payload );
						}
						$encoded = wp_json_encode( $payload, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
						if ( is_string( $encoded ) && '' !== $encoded ) {
							$data[ $safe_key ] = $has_script_strings
								? '<script type="application/ld+json">' . $encoded . "</script>"
								: $encoded;
						}
					} else {
						$data[ $safe_key ] = $entity;
					}
				}
			}

			return $data;
		} catch ( Throwable $e ) {
			return $data;
		}
	}

	/**
	 * خروجی JSON-LD در حالت بومی (فقط وقتی هیچ افزونه سئویی فعال نیست).
	 */
	public function render_native_json_ld(): void {
		try {
			if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
				return;
			}

			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id <= 0 ) {
				return;
			}

			$overrides = self::get_overrides( $post_id );
			if ( empty( $overrides['entities'] ) || ! is_array( $overrides['entities'] ) ) {
				return;
			}

			$text_patches = is_array( $overrides['text_patches'] ?? null ) ? $overrides['text_patches'] : [];
			$graph        = [];
			foreach ( $overrides['entities'] as $entity ) {
				if ( is_array( $entity ) && ! empty( $entity['@type'] ) ) {
					if ( ! empty( $text_patches ) ) {
						$this->apply_text_patches_to_node( $entity, $text_patches );
					}
					$graph[] = $entity;
				}
			}

			if ( empty( $graph ) ) {
				return;
			}

			$json = wp_json_encode(
				[
					'@context' => 'https://schema.org',
					'@graph'   => $graph,
				],
				JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			);

			if ( is_string( $json ) && '' !== $json ) {
				echo '<script type="application/ld+json">' . $json . "</script>\n";
			}
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * اعمال overrideهای اسکیما روی خروجی JSON-LD رنک مث در صفحات تکی.
	 *
	 * @param mixed $data
	 * @param mixed $jsonld
	 * @return mixed
	 */
	public function filter_json_ld( $data, $jsonld = null ) {
		try {
			if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
				return $data;
			}

			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id <= 0 || ! is_array( $data ) ) {
				return $data;
			}

			$overrides = self::get_overrides( $post_id );
			if ( empty( $overrides['disabled_types'] ) && empty( $overrides['disabled_ids'] ) && empty( $overrides['entities'] ) && empty( $overrides['text_patches'] ) ) {
				return $data;
			}

			$disabled_types = array_values( array_filter( array_map( 'strval', (array) ( $overrides['disabled_types'] ?? [] ) ) ) );
			$disabled_ids   = array_values( array_filter( array_map( 'strval', (array) ( $overrides['disabled_ids'] ?? [] ) ) ) );
			$text_patches   = is_array( $overrides['text_patches'] ?? null ) ? $overrides['text_patches'] : [];

			if ( ! empty( $disabled_types ) || ! empty( $disabled_ids ) ) {
				foreach ( $data as $key => $node ) {
					if ( ! is_array( $node ) ) {
						continue;
					}

					if ( $this->is_protected_node( $node ) ) {
						continue;
					}

					if ( $this->matches_disabled_type( $node, $disabled_types ) || $this->matches_disabled_id( $node, $disabled_ids ) ) {
						unset( $data[ $key ] );
					}
				}
			}

			if ( ! empty( $text_patches ) ) {
				foreach ( $data as $key => $node ) {
					if ( is_array( $node ) ) {
						$this->apply_text_patches_to_node( $data[ $key ], $text_patches );
					}
				}
			}

			if ( ! empty( $overrides['entities'] ) && is_array( $overrides['entities'] ) ) {
				$existing_types = $this->collect_existing_graph_types( $data );
				foreach ( $overrides['entities'] as $entity_key => $entity ) {
					if ( is_array( $entity ) && ! empty( $entity['@type'] ) ) {
						$allow_dup = ! empty( $entity['_allow_duplicate'] );
						unset( $entity['_allow_duplicate'] );
						if ( ! $allow_dup && $this->has_conflicting_type( $entity, $existing_types ) ) {
							continue;
						}
						$safe_key          = 'wp_seo_mcp_' . sanitize_key( (string) $entity_key );
						$data[ $safe_key ] = $entity;
					}
				}
			}

			return $data;
		} catch ( Throwable $e ) {
			return $data;
		}
	}

	public static function get_overrides( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return self::empty_overrides();
		}

		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return self::empty_overrides();
		}

		return [
			'disabled_types' => isset( $decoded['disabled_types'] ) && is_array( $decoded['disabled_types'] ) ? array_values( $decoded['disabled_types'] ) : [],
			'disabled_ids'   => isset( $decoded['disabled_ids'] ) && is_array( $decoded['disabled_ids'] ) ? array_values( $decoded['disabled_ids'] ) : [],
			'entities'       => isset( $decoded['entities'] ) && is_array( $decoded['entities'] ) ? $decoded['entities'] : [],
			'text_patches'   => isset( $decoded['text_patches'] ) && is_array( $decoded['text_patches'] ) ? $decoded['text_patches'] : [],
		];
	}

	public static function save_overrides( int $post_id, array $overrides ): bool {
		$normalized = [
			'disabled_types' => isset( $overrides['disabled_types'] ) && is_array( $overrides['disabled_types'] )
				? array_values( array_unique( array_filter( array_map( 'strval', $overrides['disabled_types'] ) ) ) )
				: [],
			'disabled_ids'   => isset( $overrides['disabled_ids'] ) && is_array( $overrides['disabled_ids'] )
				? array_values( array_unique( array_filter( array_map( 'strval', $overrides['disabled_ids'] ) ) ) )
				: [],
			'entities'       => isset( $overrides['entities'] ) && is_array( $overrides['entities'] )
				? $overrides['entities']
				: [],
			'text_patches'   => isset( $overrides['text_patches'] ) && is_array( $overrides['text_patches'] )
				? $overrides['text_patches']
				: [],
		];

		if ( empty( $normalized['disabled_types'] ) && empty( $normalized['disabled_ids'] ) && empty( $normalized['entities'] ) && empty( $normalized['text_patches'] ) ) {
			delete_post_meta( $post_id, self::META_KEY );
			clean_post_cache( $post_id );
			return true;
		}

		$json = wp_json_encode( $normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json || '' === $json ) {
			return false;
		}

		$current = (string) get_post_meta( $post_id, self::META_KEY, true );
		if ( $current !== $json ) {
			$saved = update_post_meta( $post_id, self::META_KEY, wp_slash( $json ) );
			if ( false === $saved ) {
				return false;
			}
		}

		clean_post_cache( $post_id );
		return true;
	}

	private static function empty_overrides(): array {
		return [
			'disabled_types' => [],
			'disabled_ids'   => [],
			'entities'       => [],
			'text_patches'   => [],
		];
	}

	/**
	 * Apply safe text_patches to a single JSON-LD node without duplicating or removing it.
	 *
	 * @param array<string, mixed> $node
	 * @param array<string, mixed> $text_patches
	 */
	private function apply_text_patches_to_node( array &$node, array $text_patches ): bool {
		$changed = false;
		$allowed = [ 'headline', 'name', 'description', 'alternateName' ];

		foreach ( $text_patches as $patch ) {
			if ( ! is_array( $patch ) || empty( $patch['text_fields'] ) || ! is_array( $patch['text_fields'] ) ) {
				continue;
			}
			$t_type = trim( (string) ( $patch['target_type'] ?? '' ) );
			$t_id   = trim( (string) ( $patch['target_id_contains'] ?? '' ) );
			if ( '' === $t_type && '' === $t_id ) {
				continue;
			}
			if ( '' !== $t_type && ! $this->matches_disabled_type( $node, [ $t_type ] ) ) {
				continue;
			}
			if ( '' !== $t_id && ! $this->matches_disabled_id( $node, [ $t_id ] ) ) {
				continue;
			}

			foreach ( $patch['text_fields'] as $fk => $fv ) {
				if ( in_array( (string) $fk, $allowed, true ) && is_string( $fv ) && '' !== $fv ) {
					$node[ (string) $fk ] = $fv;
					$changed               = true;
				}
			}
		}

		return $changed;
	}

	private function is_protected_node( array $node ): bool {
		$types = $this->extract_types( $node );
		foreach ( $types as $t ) {
			if ( in_array( $t, self::PROTECTED_TYPES, true ) ) {
				return true;
			}
		}
		return false;
	}

	private function matches_disabled_type( array $node, array $disabled_types ): bool {
		if ( empty( $disabled_types ) ) {
			return false;
		}
		foreach ( $this->extract_types( $node ) as $t ) {
			if ( in_array( $t, $disabled_types, true ) ) {
				return true;
			}
		}
		return false;
	}

	private function matches_disabled_id( array $node, array $disabled_ids ): bool {
		if ( empty( $disabled_ids ) || empty( $node['@id'] ) || ! is_string( $node['@id'] ) ) {
			return false;
		}
		foreach ( $disabled_ids as $pattern ) {
			if ( '' !== $pattern && false !== strpos( $node['@id'], $pattern ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return string[]
	 */
	private function extract_types( array $node ): array {
		if ( empty( $node['@type'] ) ) {
			return [];
		}
		if ( is_string( $node['@type'] ) ) {
			return [ $node['@type'] ];
		}
		if ( is_array( $node['@type'] ) ) {
			return array_values( array_filter( array_map( 'strval', $node['@type'] ) ) );
		}
		return [];
	}

	/**
	 * استخراج تمام نوع‌های اسکیما (lowercase) موجود در گراف فعلی برای جلوگیری از تزریق تکراری.
	 *
	 * @return array<string, true>
	 */
	private function collect_existing_graph_types( array $data ): array {
		$types = [];
		foreach ( $data as $item ) {
			if ( is_array( $item ) ) {
				foreach ( $this->extract_types( $item ) as $t ) {
					$types[ strtolower( $t ) ] = true;
				}
				if ( isset( $item['@graph'] ) && is_array( $item['@graph'] ) ) {
					foreach ( $item['@graph'] as $gn ) {
						if ( is_array( $gn ) ) {
							foreach ( $this->extract_types( $gn ) as $t ) {
								$types[ strtolower( $t ) ] = true;
							}
						}
					}
				}
				continue;
			}
			if ( is_string( $item ) ) {
				$json = preg_match( '/^\s*<script\b[^>]*>(.*?)<\/script>\s*$/is', $item, $m ) ? trim( $m[1] ) : trim( $item );
				$dec  = json_decode( $json, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $dec ) ) {
					foreach ( $this->collect_existing_graph_types( [ $dec ] ) as $tk => $tv ) {
						$types[ $tk ] = true;
					}
				}
			}
		}
		return $types;
	}

	/**
	 * @param array<string, true> $existing_types
	 */
	private function has_conflicting_type( array $entity, array $existing_types ): bool {
		foreach ( $this->extract_types( $entity ) as $t ) {
			if ( isset( $existing_types[ strtolower( $t ) ] ) ) {
				return true;
			}
		}
		return false;
	}
}
