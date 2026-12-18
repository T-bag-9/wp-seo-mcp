<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Mutations;

use WP_Error;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Mutation_Handler implements Mutation_Handler_Interface {

	private const SUPPORTED_KEYS = [
		'elementor:widget',
		'elementor:widget_batch',
		'elementor:link',
		'elementor:atomic',
		'elementor:alt_sync',
	];

	public function supports( string $field_key ): bool {
		return in_array( $field_key, self::SUPPORTED_KEYS, true );
	}

	public function required_capability( int $post_id, string $field_key ): array {
		return [
			'cap'       => 'edit_post',
			'object_id' => $post_id,
		];
	}

	public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
		$new_payload = json_decode( $new_value_raw, true );

		if ( 'elementor:widget' === $field_key ) {
			$widget_id  = is_array( $new_payload ) ? (string) ( $new_payload['widget_id'] ?? '' ) : '';
			$pref_field = is_array( $new_payload ) ? (string) ( $new_payload['field'] ?? '' ) : '';
			$live_state = '' !== $widget_id ? Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id, $pref_field ) : null;
			if ( null === $live_state ) {
				return hash( 'sha256', 'el_widget_missing:' . $post_id . ':' . $widget_id );
			}
			$snap = [
				'widget_id'   => $live_state['widget_id'],
				'widget_type' => $live_state['widget_type'],
				'field'       => $live_state['field'],
			];
			if ( is_array( $new_payload ) && array_key_exists( 'text', $new_payload ) ) {
				$snap['text'] = $live_state['text'];
			}
			if ( is_array( $new_payload ) && array_key_exists( 'tag', $new_payload ) ) {
				$snap['tag'] = $live_state['tag'];
			}
			return hash( 'sha256', 'el_widget:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( 'elementor:widget_batch' === $field_key ) {
			$items = is_array( $new_payload ) && isset( $new_payload['items'] ) && is_array( $new_payload['items'] ) ? $new_payload['items'] : [];
			$snap  = [];
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
					continue;
				}
				$wid        = (string) $item['widget_id'];
				$pref_field = (string) ( $item['field'] ?? '' );
				$live_state = Elementor_DOM_Helper::read_widget_state( $post_id, $wid, $pref_field );
				$key        = $wid . ':' . ( null !== $live_state ? (string) $live_state['field'] : $pref_field );
				if ( null === $live_state ) {
					$snap[ $key ] = '__missing__';
					continue;
				}
				$entry = [
					'widget_id'   => $live_state['widget_id'],
					'widget_type' => $live_state['widget_type'],
					'field'       => $live_state['field'],
				];
				if ( array_key_exists( 'text', $item ) ) {
					$entry['text'] = $live_state['text'];
				}
				if ( array_key_exists( 'tag', $item ) ) {
					$entry['tag'] = $live_state['tag'];
				}
				$snap[ $key ] = $entry;
			}
			ksort( $snap );
			return hash( 'sha256', 'el_widget_batch:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( 'elementor:link' === $field_key ) {
			$widget_id  = is_array( $new_payload ) ? (string) ( $new_payload['widget_id'] ?? '' ) : '';
			$live_state = '' !== $widget_id ? Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id ) : null;
			if ( null === $live_state ) {
				return hash( 'sha256', 'el_link_missing:' . $post_id . ':' . $widget_id );
			}
			$snap = [
				'widget_id'   => $live_state['widget_id'],
				'widget_type' => $live_state['widget_type'],
				'url'         => $live_state['link_url'],
				'is_external' => $live_state['link_is_external'],
				'nofollow'    => $live_state['link_nofollow'],
			];
			return hash( 'sha256', 'el_link:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( 'elementor:atomic' === $field_key ) {
			$widget_id  = is_array( $new_payload ) ? (string) ( $new_payload['widget_id'] ?? '' ) : '';
			$live_state = '' !== $widget_id ? Elementor_V2_Service::read_atomic_widget_state( $post_id, $widget_id ) : null;
			if ( null === $live_state ) {
				return hash( 'sha256', 'el_atomic_missing:' . $post_id . ':' . $widget_id );
			}
			$snap = [
				'widget_id'   => $live_state['widget_id'],
				'widget_type' => $live_state['widget_type'],
			];
			if ( is_array( $new_payload ) && array_key_exists( 'text', $new_payload ) ) {
				$snap['text'] = $live_state['text'];
			}
			if ( is_array( $new_payload ) && array_key_exists( 'tag', $new_payload ) ) {
				$snap['tag'] = $live_state['tag'];
			}
			if ( is_array( $new_payload ) && array_key_exists( 'link_url', $new_payload ) ) {
				$snap['link_url']    = $live_state['link_url'];
				$snap['is_external'] = $live_state['link_is_external'];
			}
			if ( is_array( $new_payload ) && array_key_exists( 'alt', $new_payload ) ) {
				$snap['alt'] = (string) ( $live_state['alt'] ?? '' );
			}
			return hash( 'sha256', 'el_atomic:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		// elementor:alt_sync
		$items    = is_array( $new_payload ) && isset( $new_payload['items'] ) && is_array( $new_payload['items'] ) ? $new_payload['items'] : [];
		$live_map = Elementor_V2_Service::get_image_alt_map( $post_id );
		if ( null === $live_map ) {
			return hash( 'sha256', 'el_alt_sync_missing:' . $post_id );
		}
		$snap = [];
		foreach ( $items as $item ) {
			if ( is_array( $item ) && ! empty( $item['widget_id'] ) ) {
				$wid          = (string) $item['widget_id'];
				$snap[ $wid ] = $live_map[ $wid ] ?? null;
			}
		}
		return hash( 'sha256', 'el_alt_sync:' . (string) wp_json_encode( $snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
		$payload = json_decode( $new_value, true );

		if ( 'elementor:widget' === $field_key ) {
			if ( ! is_array( $payload ) || empty( $payload['widget_id'] ) ) {
				return new WP_Error( 'mcp_invalid_elementor_payload', 'Invalid staged Elementor widget payload.' );
			}
			$live_state = Elementor_DOM_Helper::read_widget_state(
				$post_id,
				(string) $payload['widget_id'],
				(string) ( $payload['field'] ?? '' )
			);
			if ( null === $live_state ) {
				return new WP_Error( 'mcp_widget_not_found', 'Target Elementor widget was not found.' );
			}
			$live_old_payload = [
				'widget_id'   => $live_state['widget_id'],
				'widget_type' => $live_state['widget_type'],
				'field'       => $live_state['field'],
			];
			if ( array_key_exists( 'text', $payload ) ) {
				$live_old_payload['text'] = $live_state['text'];
			}
			if ( array_key_exists( 'tag', $payload ) ) {
				$live_old_payload['tag'] = $live_state['tag'];
			}

			$this->save_revision( $post_id );

			if ( ! Elementor_DOM_Helper::update_widget_text( $post_id, $payload ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to update Elementor widget text.' );
			}

			return (string) wp_json_encode( $live_old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		if ( 'elementor:widget_batch' === $field_key ) {
			$items = is_array( $payload ) && isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : [];
			if ( empty( $items ) ) {
				return new WP_Error( 'mcp_invalid_elementor_payload', 'Invalid staged Elementor widget batch payload.' );
			}

			$live_old_items = [];
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
					return new WP_Error( 'mcp_invalid_elementor_payload', 'Invalid item inside Elementor widget batch payload.' );
				}
				$live_state = Elementor_DOM_Helper::read_widget_state(
					$post_id,
					(string) $item['widget_id'],
					(string) ( $item['field'] ?? '' )
				);
				if ( null === $live_state ) {
					return new WP_Error(
						'mcp_widget_not_found',
						sprintf( 'Target Elementor widget "%s" was not found.', (string) $item['widget_id'] )
					);
				}
				$old_entry = [
					'widget_id'   => $live_state['widget_id'],
					'widget_type' => $live_state['widget_type'],
					'field'       => $live_state['field'],
				];
				if ( array_key_exists( 'text', $item ) ) {
					$old_entry['text'] = $live_state['text'];
				}
				if ( array_key_exists( 'tag', $item ) ) {
					$old_entry['tag'] = $live_state['tag'];
				}
				$live_old_items[] = $old_entry;
			}

			$this->save_revision( $post_id );

			if ( ! Elementor_DOM_Helper::update_widgets_batch( $post_id, $items ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to apply Elementor widget batch update.' );
			}

			return (string) wp_json_encode( [ 'items' => $live_old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		if ( 'elementor:link' === $field_key ) {
			if ( ! is_array( $payload ) || empty( $payload['widget_id'] ) ) {
				return new WP_Error( 'mcp_invalid_elementor_payload', 'Invalid staged Elementor link payload.' );
			}
			$live_state = Elementor_DOM_Helper::read_widget_state( $post_id, (string) $payload['widget_id'] );
			if ( null === $live_state ) {
				return new WP_Error( 'mcp_widget_not_found', 'Target Elementor widget was not found.' );
			}
			$live_old_payload = [
				'widget_id'   => $live_state['widget_id'],
				'widget_type' => $live_state['widget_type'],
				'url'         => $live_state['link_url'],
				'is_external' => $live_state['link_is_external'],
				'nofollow'    => $live_state['link_nofollow'],
			];

			$this->save_revision( $post_id );

			if ( ! Elementor_DOM_Helper::update_widget_link( $post_id, $payload ) ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to update Elementor widget link.' );
			}

			return (string) wp_json_encode( $live_old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		if ( 'elementor:atomic' === $field_key ) {
			if ( ! is_array( $payload ) || empty( $payload['widget_id'] ) ) {
				return new WP_Error( 'mcp_invalid_elementor_payload', 'Invalid staged Atomic widget payload.' );
			}
			$live_state = Elementor_V2_Service::read_atomic_widget_state( $post_id, (string) $payload['widget_id'] );
			if ( null === $live_state ) {
				return new WP_Error( 'mcp_widget_not_found', 'Target Elementor Atomic widget was not found.' );
			}
			$live_old_payload = [
				'widget_id'   => $live_state['widget_id'],
				'widget_type' => $live_state['widget_type'],
			];
			if ( array_key_exists( 'text', $payload ) ) {
				$live_old_payload['text'] = $live_state['text'];
			}
			if ( array_key_exists( 'tag', $payload ) ) {
				$live_old_payload['tag'] = $live_state['tag'];
			}
			if ( array_key_exists( 'link_url', $payload ) ) {
				$live_old_payload['link_url']    = $live_state['link_url'];
				$live_old_payload['is_external'] = $live_state['link_is_external'];
			}
			if ( array_key_exists( 'alt', $payload ) ) {
				$live_old_payload['alt'] = (string) ( $live_state['alt'] ?? '' );
			}

			$this->save_revision( $post_id );

			$res = Elementor_V2_Service::apply_atomic_widget_update( $post_id, $payload );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( ! $res ) {
				return new WP_Error( 'mcp_apply_failed', 'Failed to update Elementor Atomic widget.' );
			}

			return (string) wp_json_encode( $live_old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}

		// elementor:alt_sync
		$items = is_array( $payload ) && isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : [];
		if ( empty( $items ) ) {
			return new WP_Error( 'mcp_invalid_elementor_payload', 'Invalid staged Elementor ALT sync payload.' );
		}
		$live_map = Elementor_V2_Service::get_image_alt_map( $post_id );
		if ( null === $live_map ) {
			return new WP_Error( 'mcp_invalid_elementor_json', 'Stored _elementor_data JSON could not be parsed.' );
		}

		$live_old_items = [];
		$apply_items    = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
				continue;
			}
			$wid              = (string) $item['widget_id'];
			$live_old_items[] = [
				'widget_id' => $wid,
				'alt'       => (string) ( $live_map[ $wid ] ?? '' ),
			];
			$apply_items[]    = [
				'widget_id' => $wid,
				'alt'       => (string) ( $item['new_alt'] ?? '' ),
			];
		}

		$this->save_revision( $post_id );

		if ( ! Elementor_V2_Service::apply_alt_sync( $post_id, $apply_items ) ) {
			return new WP_Error( 'mcp_apply_failed', 'Failed to sync Elementor image alt texts.' );
		}

		return (string) wp_json_encode( [ 'items' => $live_old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
		$logged_new  = json_decode( $new_value, true );
		$old_payload = json_decode( $old_value, true );

		if ( 'elementor:widget' === $field_key ) {
			if ( ! $force && is_array( $logged_new ) && ! empty( $logged_new['widget_id'] ) ) {
				$live = Elementor_DOM_Helper::read_widget_state(
					$post_id,
					(string) $logged_new['widget_id'],
					(string) ( $logged_new['field'] ?? '' )
				);
				if ( null === $live || ! $this->widget_state_matches( $live, $logged_new ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}

			$this->save_revision( $post_id );
			return is_array( $old_payload ) && Elementor_DOM_Helper::update_widget_text( $post_id, $old_payload );
		}

		if ( 'elementor:widget_batch' === $field_key ) {
			$new_items = is_array( $logged_new ) && isset( $logged_new['items'] ) && is_array( $logged_new['items'] ) ? $logged_new['items'] : [];
			$old_items = is_array( $old_payload ) && isset( $old_payload['items'] ) && is_array( $old_payload['items'] ) ? $old_payload['items'] : [];

			if ( ! $force && ! empty( $new_items ) ) {
				foreach ( $new_items as $item ) {
					if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
						continue;
					}
					$live = Elementor_DOM_Helper::read_widget_state(
						$post_id,
						(string) $item['widget_id'],
						(string) ( $item['field'] ?? '' )
					);
					if ( null === $live || ! $this->widget_state_matches( $live, $item ) ) {
						return new WP_Error(
							'mcp_rollback_conflict',
							sprintf(
								'Current live value of widget "%s" differs from the logged applied batch state (manual edit detected). Pass force=true or review before reverting.',
								(string) $item['widget_id']
							)
						);
					}
				}
			}

			$this->save_revision( $post_id );
			return ! empty( $old_items ) && Elementor_DOM_Helper::update_widgets_batch( $post_id, $old_items );
		}

		if ( 'elementor:link' === $field_key ) {
			if ( ! $force && is_array( $logged_new ) && ! empty( $logged_new['widget_id'] ) ) {
				$live = Elementor_DOM_Helper::read_widget_state( $post_id, (string) $logged_new['widget_id'] );
				if (
					null === $live
					|| (string) ( $live['link_url'] ?? '' ) !== (string) ( $logged_new['url'] ?? '' )
					|| (string) ( $live['link_is_external'] ?? '' ) !== (string) ( $logged_new['is_external'] ?? '' )
					|| (string) ( $live['link_nofollow'] ?? '' ) !== (string) ( $logged_new['nofollow'] ?? '' )
				) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}

			$this->save_revision( $post_id );
			return is_array( $old_payload ) && Elementor_DOM_Helper::update_widget_link( $post_id, $old_payload );
		}

		if ( 'elementor:atomic' === $field_key ) {
			if ( ! $force && is_array( $logged_new ) && ! empty( $logged_new['widget_id'] ) ) {
				$live = Elementor_V2_Service::read_atomic_widget_state( $post_id, (string) $logged_new['widget_id'] );
				if ( null === $live || ! $this->atomic_state_matches( $live, $logged_new ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live value differs from the logged applied state (manual edit detected). Pass force=true or review before reverting.'
					);
				}
			}

			$this->save_revision( $post_id );
			$res = is_array( $old_payload ) ? Elementor_V2_Service::apply_atomic_widget_update( $post_id, $old_payload ) : false;
			return true === $res;
		}

		// elementor:alt_sync
		$new_items = is_array( $logged_new ) && isset( $logged_new['items'] ) && is_array( $logged_new['items'] ) ? $logged_new['items'] : [];
		if ( ! $force && ! empty( $new_items ) ) {
			$live_map = Elementor_V2_Service::get_image_alt_map( $post_id );
			if ( null === $live_map ) {
				return new WP_Error( 'mcp_rollback_conflict', 'Current _elementor_data could not be parsed.' );
			}
			foreach ( $new_items as $item ) {
				if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
					continue;
				}
				$wid = (string) $item['widget_id'];
				if ( ! array_key_exists( $wid, $live_map ) || (string) $live_map[ $wid ] !== trim( (string) ( $item['new_alt'] ?? '' ) ) ) {
					return new WP_Error(
						'mcp_rollback_conflict',
						'Current live Elementor image alt differs from logged applied state. Pass force=true or review before reverting.'
					);
				}
			}
		}

		$this->save_revision( $post_id );
		$old_items = is_array( $old_payload ) && isset( $old_payload['items'] ) && is_array( $old_payload['items'] ) ? $old_payload['items'] : [];
		return ! empty( $old_items ) && Elementor_V2_Service::apply_alt_sync( $post_id, $old_items );
	}

	/**
	 * راستی‌آزمایی پس‌ازنوشتن (Read-After-Write): خوانش مجدد از _elementor_data و تطبیق دقیق با مقدار نوشته‌شده.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_written_state( int $post_id, string $field_key, string $expected_new_value ): array {
		$expected = json_decode( $expected_new_value, true );
		if ( ! is_array( $expected ) ) {
			return [
				'verified'  => false,
				'status'    => 'mismatch',
				'field_key' => $field_key,
			];
		}

		if ( 'elementor:widget' === $field_key ) {
			$widget_id = (string) ( $expected['widget_id'] ?? '' );
			$field     = (string) ( $expected['field'] ?? '' );
			$live      = '' !== $widget_id ? Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id, $field ) : null;
			$matched   = null !== $live && $this->widget_state_matches( $live, $expected );

			return [
				'verified'  => $matched,
				'status'    => $matched ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		if ( 'elementor:widget_batch' === $field_key ) {
			$items = isset( $expected['items'] ) && is_array( $expected['items'] ) ? $expected['items'] : [];
			if ( empty( $items ) ) {
				return [
					'verified'  => false,
					'status'    => 'mismatch',
					'field_key' => $field_key,
				];
			}

			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
					continue;
				}
				$wid  = (string) $item['widget_id'];
				$live = Elementor_DOM_Helper::read_widget_state( $post_id, $wid, (string) ( $item['field'] ?? '' ) );
				if ( null === $live || ! $this->widget_state_matches( $live, $item ) ) {
					return [
						'verified'         => false,
						'status'           => 'mismatch',
						'field_key'        => $field_key,
						'failed_widget_id' => $wid,
					];
				}
			}

			return [
				'verified'       => true,
				'status'         => 'verified',
				'field_key'      => $field_key,
				'verified_count' => count( $items ),
			];
		}

		if ( 'elementor:link' === $field_key ) {
			$widget_id = (string) ( $expected['widget_id'] ?? '' );
			$live      = '' !== $widget_id ? Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id ) : null;
			$matched   = null !== $live
				&& (string) ( $live['link_url'] ?? '' ) === (string) ( $expected['url'] ?? '' )
				&& (string) ( $live['link_is_external'] ?? '' ) === (string) ( $expected['is_external'] ?? '' )
				&& (string) ( $live['link_nofollow'] ?? '' ) === (string) ( $expected['nofollow'] ?? '' );

			return [
				'verified'  => $matched,
				'status'    => $matched ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		if ( 'elementor:atomic' === $field_key ) {
			$widget_id = (string) ( $expected['widget_id'] ?? '' );
			$live      = '' !== $widget_id ? Elementor_V2_Service::read_atomic_widget_state( $post_id, $widget_id ) : null;
			$matched   = null !== $live && $this->atomic_state_matches( $live, $expected );

			return [
				'verified'  => $matched,
				'status'    => $matched ? 'verified' : 'mismatch',
				'field_key' => $field_key,
			];
		}

		// elementor:alt_sync
		$items    = isset( $expected['items'] ) && is_array( $expected['items'] ) ? $expected['items'] : [];
		$live_map = Elementor_V2_Service::get_image_alt_map( $post_id );
		if ( null === $live_map || empty( $items ) ) {
			return [
				'verified'  => false,
				'status'    => 'mismatch',
				'field_key' => $field_key,
			];
		}

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['widget_id'] ) ) {
				continue;
			}
			$wid = (string) $item['widget_id'];
			if ( ! array_key_exists( $wid, $live_map ) || (string) $live_map[ $wid ] !== trim( (string) ( $item['new_alt'] ?? '' ) ) ) {
				return [
					'verified'  => false,
					'status'    => 'mismatch',
					'field_key' => $field_key,
				];
			}
		}

		return [
			'verified'  => true,
			'status'    => 'verified',
			'field_key' => $field_key,
		];
	}

	private function save_revision( int $post_id ): void {
		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}
	}

	private function widget_state_matches( array $live, array $logged_new ): bool {
		if ( array_key_exists( 'text', $logged_new ) && (string) ( $live['text'] ?? '' ) !== (string) $logged_new['text'] ) {
			return false;
		}
		if ( array_key_exists( 'tag', $logged_new ) && (string) ( $live['tag'] ?? '' ) !== (string) $logged_new['tag'] ) {
			return false;
		}
		return true;
	}

	private function atomic_state_matches( array $live, array $logged_new ): bool {
		if ( array_key_exists( 'text', $logged_new ) && (string) ( $live['text'] ?? '' ) !== (string) $logged_new['text'] ) {
			return false;
		}
		if ( array_key_exists( 'tag', $logged_new ) && (string) ( $live['tag'] ?? '' ) !== (string) $logged_new['tag'] ) {
			return false;
		}
		if ( array_key_exists( 'link_url', $logged_new ) ) {
			if ( (string) ( $live['link_url'] ?? '' ) !== (string) $logged_new['link_url'] ) {
				return false;
			}
			if ( array_key_exists( 'is_external', $logged_new ) && (bool) ( $live['link_is_external'] ?? false ) !== (bool) $logged_new['is_external'] ) {
				return false;
			}
		}
		if ( array_key_exists( 'alt', $logged_new ) && (string) ( $live['alt'] ?? '' ) !== (string) $logged_new['alt'] ) {
			return false;
		}
		return true;
	}
}
