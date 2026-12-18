<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Integrations\Gutenberg_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Gutenberg_Mutation_Handler implements Mutation_Handler_Interface {

	public function supports( string $field_key ): bool {
		return in_array( $field_key, [ 'gutenberg:block', 'gutenberg:alt_sync' ], true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		if ( 'gutenberg:block' === $field_key ) {
			$payload    = json_decode( $new_value_raw, true );
			$block_path = is_array( $payload ) ? (string) ( $payload['block_path'] ?? '' ) : '';
			if ( '' === $block_path ) {
				return hash( 'sha256', 'gb_block_missing:' . $post_id );
			}
			$state = Gutenberg_Service::read_block_state( $post_id, $block_path );
			if ( null === $state ) {
				return hash( 'sha256', 'gb_block_missing:' . $post_id . ':' . $block_path );
			}
			return hash( 'sha256', 'gb_block:' . (string) ( $state['block_hash'] ?? '' ) );
		}

		// gutenberg:alt_sync
		$items    = json_decode( $new_value_raw, true );
		$items    = is_array( $items ) ? $items : [];
		$live_map = Gutenberg_Service::get_image_alt_map( $post_id );
		$snap     = [];
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['block_path'] ) && '' !== (string) $item['block_path'] ) {
				$bp          = (string) $item['block_path'];
				$snap[ $bp ] = $live_map[ $bp ] ?? null;
			}
		}
		return hash( 'sha256', 'gb_alt_sync:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		if ( 'gutenberg:block' === $field_key ) {
			$payload    = json_decode( $new_value, true );
			$block_path = is_array( $payload ) ? (string) ( $payload['block_path'] ?? '' ) : '';
			if ( ! is_array( $payload ) || '' === $block_path ) {
				return new WP_Error( 'mcp_invalid_gutenberg_payload', 'Invalid staged Gutenberg block payload.' );
			}

			$live_state = Gutenberg_Service::read_block_state( $post_id, $block_path );
			if ( null === $live_state ) {
				return new WP_Error( 'mcp_block_not_found', "Gutenberg block at path '{$block_path}' was not found." );
			}

			$live_old = [
				'block_path' => $block_path,
				'block_name' => (string) ( $live_state['block_name'] ?? '' ),
			];
			if ( 'core/table' === $live_old['block_name'] ) {
				$sec = (string) ( $payload['table_section'] ?? 'body' );
				$row = isset( $payload['row'] ) ? (int) $payload['row'] : -1;
				$col = isset( $payload['col'] ) ? (int) $payload['col'] : -1;
				$cell_val = Gutenberg_Service::read_table_cell( $post_id, $block_path, $sec, $row, $col );
				if ( is_wp_error( $cell_val ) ) {
					return $cell_val;
				}
				$live_old['table_section'] = $sec;
				$live_old['row']           = $row;
				$live_old['col']           = $col;
				$live_old['text']          = $cell_val;
			} else {
				foreach ( [ 'text', 'level', 'url', 'is_external', 'nofollow', 'alt', 'caption', 'citation', 'summary' ] as $prop ) {
					if ( array_key_exists( $prop, $payload ) && array_key_exists( $prop, $live_state ) ) {
						$live_old[ $prop ] = $live_state[ $prop ];
					}
				}
			}

			if ( function_exists( 'wp_save_post_revision' ) ) {
				wp_save_post_revision( $post_id );
			}

			$applied = Gutenberg_Service::apply_block_update( $post_id, $payload );
			if ( is_wp_error( $applied ) ) {
				return $applied;
			}

			return (string) wp_json_encode( $live_old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		// gutenberg:alt_sync
		$items = json_decode( $new_value, true );
		if ( ! is_array( $items ) || empty( $items ) ) {
			return new WP_Error( 'mcp_invalid_gutenberg_payload', 'Invalid staged Gutenberg ALT sync payload.' );
		}

		$live_map       = Gutenberg_Service::get_image_alt_map( $post_id );
		$live_old_items = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['block_path'] ) || '' === (string) $item['block_path'] ) {
				continue;
			}
			$bp               = (string) $item['block_path'];
			$live_old_items[] = [
				'block_path' => $bp,
				'alt'        => (string) ( $live_map[ $bp ] ?? '' ),
			];
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		$applied = Gutenberg_Service::apply_alt_sync( $post_id, $items );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		return (string) wp_json_encode( $live_old_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		if ( 'gutenberg:block' === $field_key ) {
			$logged_new = json_decode( $new_value, true );
			$old_state  = json_decode( $old_value, true );
			$block_path = is_array( $old_state ) ? (string) ( $old_state['block_path'] ?? '' ) : '';

			if ( ! $force && is_array( $logged_new ) && '' !== $block_path ) {
				if ( 'core/table' === (string) ( $logged_new['block_name'] ?? '' ) ) {
					$sec      = (string) ( $logged_new['table_section'] ?? 'body' );
					$row      = isset( $logged_new['row'] ) ? (int) $logged_new['row'] : -1;
					$col      = isset( $logged_new['col'] ) ? (int) $logged_new['col'] : -1;
					$live_val = Gutenberg_Service::read_table_cell( $post_id, $block_path, $sec, $row, $col );
					if ( is_wp_error( $live_val ) || $live_val !== (string) ( $logged_new['text'] ?? '' ) ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							'Current live Gutenberg table cell differs from logged applied state. Pass force=true or review before reverting.'
						);
					}
				} else {
					$live_state = Gutenberg_Service::read_block_state( $post_id, $block_path );
					if ( null === $live_state ) {
						return new WP_Error( 'mcp_rollback_conflict', 'Target Gutenberg block no longer exists.' );
					}
					foreach ( [ 'text', 'level', 'url', 'is_external', 'nofollow', 'alt', 'caption', 'citation', 'summary' ] as $prop ) {
						if ( array_key_exists( $prop, $logged_new ) && ( $live_state[ $prop ] ?? null ) !== $logged_new[ $prop ] ) {
							return new WP_Error(
								'mcp_rollback_conflict',
								'Current live Gutenberg block differs from logged applied state. Pass force=true or review before reverting.'
							);
						}
					}
				}
			}

			if ( function_exists( 'wp_save_post_revision' ) ) {
				wp_save_post_revision( $post_id );
			}

			$res = is_array( $old_state ) && '' !== $block_path ? Gutenberg_Service::apply_block_update( $post_id, $old_state ) : false;
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return (bool) $res;
		}

		// gutenberg:alt_sync
		$new_items = json_decode( $new_value, true );
		if ( ! $force && is_array( $new_items ) && ! empty( $new_items ) ) {
			$live_map = Gutenberg_Service::get_image_alt_map( $post_id );
			foreach ( $new_items as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['block_path'] ) || '' === (string) $item['block_path'] ) {
					continue;
				}
				$bp = (string) $item['block_path'];
				if ( ! array_key_exists( $bp, $live_map ) || (string) $live_map[ $bp ] !== (string) ( $item['alt'] ?? '' ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live Gutenberg image alt differs from logged applied state. Pass force=true or review before reverting.'
					);
				}
			}
		}

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		$old_items = json_decode( $old_value, true );
		$res       = is_array( $old_items ) && ! empty( $old_items ) ? Gutenberg_Service::apply_alt_sync( $post_id, $old_items ) : false;
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return (bool) $res;
	}
}
