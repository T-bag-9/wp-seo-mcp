<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mutation_Bus handler for media:resize rollback and read-after-write verification.
 * Resizing itself is executed by Bulk_Job_Runner (bulk_media_resize).
 */
class Media_Mutation_Handler implements Mutation_Handler_Interface {

	public function supports( string $field_key ): bool {
		return 'media:resize' === $field_key;
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'manage_options',
			'object_id' => null,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$meta     = function_exists( 'wp_get_attachment_metadata' ) ? wp_get_attachment_metadata( $post_id ) : [];
		$meta     = is_array( $meta ) ? $meta : [];
		$file     = function_exists( 'get_attached_file' ) ? (string) get_attached_file( $post_id ) : '';
		$filesize = ( '' !== $file && @file_exists( $file ) ) ? (int) @filesize( $file ) : (int) ( $meta['filesize'] ?? 0 );

		$payload = [
			'width'    => (int) ( $meta['width'] ?? 0 ),
			'height'   => (int) ( $meta['height'] ?? 0 ),
			'filesize' => $filesize,
		];

		return hash( 'sha256', (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		return new WP_Error(
			'mcp_media_resize_use_bulk_runner',
			'Use bulk_media_resize job to execute image resizing; Media_Mutation_Handler supports rollback and verification.'
		);
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$old_arr = json_decode( $old_value, true );
		$new_arr = json_decode( $new_value, true );
		if ( ! is_array( $old_arr ) || ! is_array( $new_arr ) ) {
			return new WP_Error( 'mcp_invalid_rollback_state', 'Logged media:resize rollback metadata is invalid JSON.' );
		}

		$file_path = function_exists( 'get_attached_file' ) ? (string) get_attached_file( $post_id ) : '';
		if ( '' === $file_path || ! file_exists( $file_path ) ) {
			return new WP_Error( 'mcp_media_file_missing', sprintf( 'Attachment file for ID %d could not be found.', $post_id ) );
		}

		$backup_path = isset( $new_arr['backup_path'] ) && is_string( $new_arr['backup_path'] ) ? trim( $new_arr['backup_path'] ) : '';
		if ( '' === $backup_path || ! file_exists( $backup_path ) ) {
			return new WP_Error( 'mcp_media_backup_missing', 'Backup file (.mcp-orig.*) is missing or was not preserved.' );
		}

		// Strict path safety: prevent path traversal or arbitrary file overwrite.
		$real_file   = realpath( $file_path );
		$real_backup = realpath( $backup_path );
		if ( false === $real_file || false === $real_backup ) {
			return new WP_Error( 'mcp_media_path_invalid', 'Could not resolve canonical attachment or backup path.' );
		}
		if ( dirname( $real_backup ) !== dirname( $real_file ) ) {
			return new WP_Error( 'mcp_media_backup_path_violation', 'Backup file must reside in the same directory as the attachment.' );
		}
		$file_ext      = strtolower( (string) pathinfo( $real_file, PATHINFO_EXTENSION ) );
		$expected_tail = '.mcp-orig.' . $file_ext;
		if ( '' === $file_ext || ! str_ends_with( strtolower( basename( $real_backup ) ), $expected_tail ) ) {
			return new WP_Error( 'mcp_media_backup_extension_mismatch', 'Backup file must end with .mcp-orig.{ext} matching the attachment.' );
		}

		$current_meta = function_exists( 'wp_get_attachment_metadata' ) ? wp_get_attachment_metadata( $post_id ) : [];
		$current_meta = is_array( $current_meta ) ? $current_meta : [];

		if ( ! $force ) {
			$exp_w = (int) ( $new_arr['width'] ?? 0 );
			$exp_h = (int) ( $new_arr['height'] ?? 0 );
			$cur_w = (int) ( $current_meta['width'] ?? 0 );
			$cur_h = (int) ( $current_meta['height'] ?? 0 );
			if ( ( $exp_w > 0 && $cur_w > 0 && $cur_w !== $exp_w ) || ( $exp_h > 0 && $cur_h > 0 && $cur_h !== $exp_h ) ) {
				return new WP_Error(
					'mcp_rollback_conflict',
					sprintf(
						'Current attachment dimensions (%dx%d) differ from logged resized dimensions (%dx%d). Pass force=true to overwrite.',
						$cur_w,
						$cur_h,
						$exp_w,
						$exp_h
					)
				);
			}
		}

		if ( ! @copy( $real_backup, $real_file ) ) {
			return new WP_Error( 'mcp_media_restore_failed', 'Failed to restore original image from backup file.' );
		}

		$restored_meta             = $current_meta;
		$restored_meta['width']    = (int) ( $old_arr['width'] ?? ( $current_meta['width'] ?? 0 ) );
		$restored_meta['height']   = (int) ( $old_arr['height'] ?? ( $current_meta['height'] ?? 0 ) );
		$restored_meta['filesize'] = (int) ( @filesize( $real_file ) ?: ( $old_arr['filesize'] ?? 0 ) );

		if ( function_exists( 'wp_update_attachment_metadata' ) ) {
			wp_update_attachment_metadata( $post_id, $restored_meta );
		}

		@unlink( $real_backup );

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post_id );
		}

		return true;
	}

	/**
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

		$meta  = function_exists( 'wp_get_attachment_metadata' ) ? wp_get_attachment_metadata( $post_id ) : [];
		$meta  = is_array( $meta ) ? $meta : [];
		$exp_w = (int) ( $expected['width'] ?? 0 );
		$exp_h = (int) ( $expected['height'] ?? 0 );
		$cur_w = (int) ( $meta['width'] ?? 0 );
		$cur_h = (int) ( $meta['height'] ?? 0 );

		$matches = ( $exp_w === $cur_w && $exp_h === $cur_h );

		return [
			'verified'  => $matches,
			'status'    => $matches ? 'verified' : 'mismatch',
			'field_key' => $field_key,
		];
	}
}
