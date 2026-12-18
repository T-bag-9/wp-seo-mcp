<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Performance\Perf_Cache_Bridge;
use WP_SEO_MCP\Performance\Perf_Runtime_Tweaks;
use WP_SEO_MCP\Security\Atomic_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mutation_Bus handler for reversible runtime performance tweaks (perf:tweak)
 * and the emergency kill-switch (perf:kill_switch).
 */
class Performance_Mutation_Handler implements Mutation_Handler_Interface {

	private const LOCK_KEY = '_wp_seo_mcp_lock_perf_tweaks';

	public function supports( string $field_key ): bool {
		return in_array( $field_key, [ 'perf:tweak', 'perf:kill_switch' ], true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'manage_options',
			'object_id' => null,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$live = Perf_Runtime_Tweaks::get_tweaks();
		ksort( $live );
		return hash( 'sha256', (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$decoded = json_decode( $new_value, true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'mcp_invalid_perf_payload', 'Performance mutation payload must be a valid JSON object.' );
		}

		$token = Atomic_Lock::acquire( self::LOCK_KEY, 10, 1500 );
		if ( null === $token ) {
			return new WP_Error( 'mcp_lock_busy', 'Performance tweaks lock is currently held by another request.' );
		}

		try {
			$live = Perf_Runtime_Tweaks::get_tweaks();
			ksort( $live );
			$latest_old = (string) wp_json_encode( $live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			if ( 'perf:kill_switch' === $field_key ) {
				$merged = $live;
				$merged['kill_switch'] = ! empty( $decoded['kill_switch'] );
			} else {
				$merged = Perf_Runtime_Tweaks::sanitize_tweaks( $decoded, $live );
			}

			update_option( Perf_Runtime_Tweaks::OPTION_KEY, $merged, false );

			if ( class_exists( Perf_Cache_Bridge::class ) ) {
				if ( $post_id > 0 ) {
					Perf_Cache_Bridge::queue_post_purge( $post_id );
				} else {
					Perf_Cache_Bridge::purge_site_cache();
				}
			}

			return $latest_old;
		} finally {
			Atomic_Lock::release( self::LOCK_KEY, $token );
		}
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$old_arr = json_decode( $old_value, true );
		if ( ! is_array( $old_arr ) ) {
			return new WP_Error( 'mcp_invalid_rollback_state', 'Logged old_value for performance rollback is invalid.' );
		}

		$token = Atomic_Lock::acquire( self::LOCK_KEY, 10, 1500 );
		if ( null === $token ) {
			return new WP_Error( 'mcp_lock_busy', 'Performance tweaks lock is currently held by another request.' );
		}

		try {
			if ( ! $force ) {
				$live         = Perf_Runtime_Tweaks::get_tweaks();
				$expected_new = json_decode( $new_value, true );
				if ( is_array( $expected_new ) ) {
					foreach ( $expected_new as $k => $v ) {
						if ( array_key_exists( $k, $live ) && $live[ $k ] !== $v ) {
							return new WP_Error(
								'mcp_rollback_conflict',
								sprintf( 'Current live performance tweak "%s" differs from logged applied state. Pass force=true to overwrite.', (string) $k )
							);
						}
					}
				}
			}

			$restored = Perf_Runtime_Tweaks::sanitize_tweaks( $old_arr, Perf_Runtime_Tweaks::get_default_tweaks() );
			update_option( Perf_Runtime_Tweaks::OPTION_KEY, $restored, false );

			if ( class_exists( Perf_Cache_Bridge::class ) ) {
				if ( $post_id > 0 ) {
					Perf_Cache_Bridge::queue_post_purge( $post_id );
				} else {
					Perf_Cache_Bridge::purge_site_cache();
				}
			}

			return true;
		} finally {
			Atomic_Lock::release( self::LOCK_KEY, $token );
		}
	}

	/**
	 * Read-after-write verification for perf:tweak and perf:kill_switch.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		$expected = json_decode( $expected_new_value, true );
		if ( ! is_array( $expected ) ) {
			return [
				'verified'  => false,
				'status'    => 'unverifiable',
				'field_key' => $field_key,
			];
		}

		$live      = Perf_Runtime_Tweaks::get_tweaks();
		$sanitized = Perf_Runtime_Tweaks::sanitize_tweaks( $expected, $live );
		$matches   = true;
		foreach ( array_keys( $expected ) as $k ) {
			if ( array_key_exists( $k, $live ) && $live[ $k ] !== $sanitized[ $k ] ) {
				$matches = false;
				break;
			}
		}

		return [
			'verified'  => $matches,
			'status'    => $matches ? 'verified' : 'mismatch',
			'field_key' => $field_key,
		];
	}
}
