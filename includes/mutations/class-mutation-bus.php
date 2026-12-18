<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mutation_Bus {

	/**
	 * @var Mutation_Handler_Interface[]
	 */
	private array $handlers = [];

	/**
	 * @param Mutation_Handler_Interface[] $handlers
	 */
	public function __construct( array $handlers = [] ) {
		foreach ( $handlers as $handler ) {
			$this->register_handler( $handler );
		}
	}

	public function register_handler( Mutation_Handler_Interface $handler ): void {
		$this->handlers[] = $handler;
	}

	public function resolve( string $field_key ): ?Mutation_Handler_Interface {
		foreach ( $this->handlers as $handler ) {
			if ( $handler->supports( $field_key ) ) {
				return $handler;
			}
		}
		return null;
	}

	/**
	 * @return true|WP_Error
	 */
	public function assert_capability( Mutation_Handler_Interface $handler, int $post_id, string $field_key ) {
		$req = $handler->required_capability( $post_id, $field_key );
		$cap = (string) ( $req['cap'] ?? 'manage_options' );
		$oid = $req['object_id'] ?? null;

		$allowed = null !== $oid
			? current_user_can( $cap, (int) $oid )
			: current_user_can( $cap );

		if ( ! $allowed ) {
			return new WP_Error(
				'mcp_cap_denied',
				sprintf( 'Permission denied (%s required for %s).', $cap, $field_key )
			);
		}

		return true;
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return hash( 'sha256', 'unknown:' . $field_key . ':' . $post_id );
		}
		return $handler->compute_snapshot_hash( $post_id, $field_key, $new_value_raw );
	}

	/**
	 * @return string|WP_Error
	 */
	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error(
				'mcp_unsupported_field_key',
				sprintf( 'No mutation handler registered for field_key "%s".', $field_key )
			);
		}

		$cap_check = $this->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		return $handler->apply( $post_id, $field_key, $old_value, $new_value );
	}

	/**
	 * @return bool|WP_Error
	 */
	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return new WP_Error(
				'mcp_unsupported_field_key',
				sprintf( 'No mutation handler registered for field_key "%s".', $field_key )
			);
		}

		$cap_check = $this->assert_capability( $handler, $post_id, $field_key );
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}

		return $handler->rollback( $post_id, $field_key, $old_value, $new_value, $force );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write Verification) از طریق هندلر اختصاصی یا تغییر هش اسنپ‌شات.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_applied( int $post_id, string $field_key, string $expected_new_value, ?string $pre_apply_hash = null ): array {
		$handler = $this->resolve( $field_key );
		if ( null === $handler ) {
			return [
				'verified'  => false,
				'status'    => 'unverifiable',
				'field_key' => $field_key,
			];
		}

		if ( method_exists( $handler, 'verify_written_state' ) ) {
			$ver = (array) $handler->verify_written_state( $post_id, $field_key, $expected_new_value );
			if ( 'unverifiable' !== ( $ver['status'] ?? '' ) || null === $pre_apply_hash || '' === $pre_apply_hash ) {
				return $ver;
			}
		}

		if ( null !== $pre_apply_hash && '' !== $pre_apply_hash ) {
			$post_hash = $handler->compute_snapshot_hash( $post_id, $field_key, $expected_new_value );
			$changed   = ! hash_equals( $pre_apply_hash, $post_hash );
			return [
				'verified'  => $changed,
				'status'    => $changed ? 'verified_by_hash' : 'hash_unchanged',
				'field_key' => $field_key,
			];
		}

		return [
			'verified'  => true,
			'status'    => 'unverifiable',
			'field_key' => $field_key,
		];
	}
}
