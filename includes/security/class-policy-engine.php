<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Policy_Engine {

	public const OPTION_KEY = 'wp_seo_mcp_policies';

	/**
	 * @return array<string, mixed>
	 */
	public static function get_default_policies(): array {
		return [
			'protected_post_ids'            => [],
			'protected_terms'               => [],
			'require_staging_for_protected' => true,
			'block_writes_on_protected'     => false,
			'forbid_url_slug_changes'       => true,
			'max_batch_operations'          => 25,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_policies(): array {
		$saved = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}
		$merged = wp_parse_args( $saved, self::get_default_policies() );

		$merged['protected_post_ids'] = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', is_array( $merged['protected_post_ids'] ) ? $merged['protected_post_ids'] : [] ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);
		$merged['protected_terms'] = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_title', is_array( $merged['protected_terms'] ) ? $merged['protected_terms'] : [] ),
					static fn( string $t ): bool => '' !== $t
				)
			)
		);
		$merged['require_staging_for_protected'] = ! empty( $merged['require_staging_for_protected'] );
		$merged['block_writes_on_protected']     = ! empty( $merged['block_writes_on_protected'] );
		$merged['forbid_url_slug_changes']       = ! empty( $merged['forbid_url_slug_changes'] );
		$merged['max_batch_operations']          = max( 1, min( 50, (int) $merged['max_batch_operations'] ) );

		return $merged;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function save_policies( array $input ): array {
		$current = $this->get_policies();

		if ( array_key_exists( 'protected_post_ids', $input ) && is_array( $input['protected_post_ids'] ) ) {
			$current['protected_post_ids'] = array_values(
				array_unique(
					array_filter(
						array_map( 'intval', $input['protected_post_ids'] ),
						static fn( int $id ): bool => $id > 0
					)
				)
			);
		}
		if ( array_key_exists( 'protected_terms', $input ) && is_array( $input['protected_terms'] ) ) {
			$current['protected_terms'] = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_title', array_map( 'strval', $input['protected_terms'] ) ),
						static fn( string $t ): bool => '' !== $t
					)
				)
			);
		}
		if ( array_key_exists( 'require_staging_for_protected', $input ) ) {
			$current['require_staging_for_protected'] = ! empty( $input['require_staging_for_protected'] );
		}
		if ( array_key_exists( 'block_writes_on_protected', $input ) ) {
			$current['block_writes_on_protected'] = ! empty( $input['block_writes_on_protected'] );
		}
		if ( array_key_exists( 'forbid_url_slug_changes', $input ) ) {
			$current['forbid_url_slug_changes'] = ! empty( $input['forbid_url_slug_changes'] );
		}
		if ( array_key_exists( 'max_batch_operations', $input ) ) {
			$current['max_batch_operations'] = max( 1, min( 50, (int) $input['max_batch_operations'] ) );
		}

		update_option( self::OPTION_KEY, $current, false );
		return $this->get_policies();
	}

	public function is_post_protected( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		$policies = $this->get_policies();
		if ( in_array( $post_id, $policies['protected_post_ids'], true ) ) {
			return true;
		}

		if ( ! empty( $policies['protected_terms'] ) ) {
			foreach ( [ 'category', 'post_tag' ] as $tax ) {
				$terms = function_exists( 'wp_get_post_terms' ) ? wp_get_post_terms( $post_id, $tax ) : [];
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$slug = is_object( $term ) ? (string) ( $term->slug ?? '' ) : ( is_array( $term ) ? (string) ( $term['slug'] ?? '' ) : '' );
						if ( '' !== $slug && in_array( sanitize_title( $slug ), $policies['protected_terms'], true ) ) {
							return true;
						}
					}
				}
			}
		}

		return false;
	}

	/**
	 * Deterministic PHP-enforced policy evaluation for AI write operations.
	 *
	 * @param array<string, mixed> $context
	 * @return array{allowed: bool, force_staging: bool, rule_code: string, reason: string}
	 */
	public function evaluate( string $operation, int $post_id = 0, array $context = [] ): array {
		$policies  = $this->get_policies();
		$op        = sanitize_key( $operation );
		$field_key = sanitize_key( (string) ( $context['field_key'] ?? '' ) );

		if (
			$policies['forbid_url_slug_changes']
			&& (
				in_array( $op, [ 'post_name', 'slug', 'slug_change' ], true )
				|| 'post_name' === $field_key
				|| ! empty( $context['changes_slug'] )
			)
		) {
			return [
				'allowed'       => false,
				'force_staging' => false,
				'rule_code'     => 'policy_slug_change_forbidden',
				'reason'        => 'URL slug changes are forbidden by SEO Policy Engine (forbid_url_slug_changes=true).',
			];
		}

		if ( isset( $context['batch_size'] ) && (int) $context['batch_size'] > $policies['max_batch_operations'] ) {
			return [
				'allowed'       => false,
				'force_staging' => false,
				'rule_code'     => 'policy_batch_limit_exceeded',
				'reason'        => sprintf(
					'Batch size (%d) exceeds policy max_batch_operations (%d).',
					(int) $context['batch_size'],
					$policies['max_batch_operations']
				),
			];
		}

		if ( $post_id > 0 && $this->is_post_protected( $post_id ) ) {
			if ( $policies['block_writes_on_protected'] ) {
				return [
					'allowed'       => false,
					'force_staging' => false,
					'rule_code'     => 'policy_protected_write_blocked',
					'reason'        => sprintf( 'Post ID %d is protected by SEO Policy Engine (block_writes_on_protected=true).', $post_id ),
				];
			}

			if ( $policies['require_staging_for_protected'] ) {
				return [
					'allowed'       => true,
					'force_staging' => true,
					'rule_code'     => 'policy_protected_force_staging',
					'reason'        => sprintf( 'Post ID %d is protected; mutation must be staged for human approval.', $post_id ),
				];
			}
		}

		return [
			'allowed'       => true,
			'force_staging' => false,
			'rule_code'     => 'policy_allowed',
			'reason'        => 'Operation complies with active SEO policies.',
		];
	}

	/**
	 * Human- and machine-readable policy summary for wp-seo://seo/config.
	 *
	 * @return array<string, mixed>
	 */
	public function get_summary(): array {
		$p = $this->get_policies();
		return [
			'protected_post_ids'            => $p['protected_post_ids'],
			'protected_terms'               => $p['protected_terms'],
			'require_staging_for_protected' => $p['require_staging_for_protected'],
			'block_writes_on_protected'     => $p['block_writes_on_protected'],
			'forbid_url_slug_changes'       => $p['forbid_url_slug_changes'],
			'max_batch_operations'          => $p['max_batch_operations'],
		];
	}
}
