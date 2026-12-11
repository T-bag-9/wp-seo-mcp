<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Meta_Mutation_Handler implements Mutation_Handler_Interface {

	private SEO_Adapter_Interface $adapter;

	public function __construct( SEO_Adapter_Interface $adapter ) {
		$this->adapter = $adapter;
	}

	public function supports( string $field_key ): bool {
		return 'media:alt' === $field_key || 0 === strpos( $field_key, 'seo:' );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		return hash( 'sha256', 'field:' . $field_key . ':' . $this->read_field_value( $post_id, $field_key ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$latest_old = $this->read_field_value( $post_id, $field_key );
		if ( ! $this->write_field_value( $post_id, $field_key, $new_value ) ) {
			return new WP_Error( 'mcp_apply_failed', 'Failed to write field value to database.' );
		}

		return $latest_old;
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( ! $force ) {
			$live_val = $this->read_field_value( $post_id, $field_key );
			if ( $live_val !== $new_value ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					'Current live value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
				);
			}
		}

		return $this->write_field_value( $post_id, $field_key, $old_value );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write): خوانش مجدد از دیتابیس/آداپتور و تطبیق با مقدار نوشته‌شده.
	 *
	 * @return array{verified: bool, status: string, field_key: string, expected?: string, actual?: string}
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		$actual = $this->read_field_value( $post_id, $field_key );
		if ( $actual === $expected_new_value ) {
			return [
				'verified'  => true,
				'status'    => 'verified',
				'field_key' => $field_key,
			];
		}

		return [
			'verified'  => false,
			'status'    => 'mismatch',
			'field_key' => $field_key,
			'expected'  => $expected_new_value,
			'actual'    => $actual,
		];
	}

	private function read_field_value( int $post_id, string $field_key ): string {
		if ( 'media:alt' === $field_key ) {
			return (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
		}

		if ( 0 === strpos( $field_key, 'seo:' ) ) {
			$seo_field = substr( $field_key, 4 );
			return $this->adapter->get_field( $post_id, $seo_field );
		}

		return '';
	}

	private function write_field_value( int $post_id, string $field_key, string $value ): bool {
		if ( 'media:alt' === $field_key ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, '_wp_attachment_image_alt' );
				return true;
			}
			$current = (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
			return $current === $value ? true : false !== update_post_meta( $post_id, '_wp_attachment_image_alt', wp_slash( $value ) );
		}

		if ( 0 === strpos( $field_key, 'seo:' ) ) {
			$seo_field = substr( $field_key, 4 );
			return $this->adapter->update_field( $post_id, $seo_field, $value );
		}

		return false;
	}
}
