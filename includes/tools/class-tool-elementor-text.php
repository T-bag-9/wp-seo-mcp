<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Elementor_Text {

	private const ALLOWED_TAGS        = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ];
	private const LINK_WIDGET_TYPES   = [ 'button', 'heading', 'icon-box', 'image-box' ];
	private const ATOMIC_TEXT_WIDGETS = [ 'e-heading', 'e-paragraph', 'e-button' ];
	private const MAX_BATCH_ITEMS     = 20;

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'edit_elementor_text',
			'Lightweight and safe tool to list Elementor text widgets (classic, extended, repeaters like accordion/tabs/icon-list/price-table, WoodMart wd_title, and Atomic V4), or safely update ONLY text, heading tag, or widget link with dynamic-tag and edit-lock protection.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'post_id' ],
				'properties' => [
					'action'          => [
						'type'        => 'string',
						'enum'        => [ 'list_widgets', 'update_widget', 'batch_update_widgets', 'update_link', 'update_atomic_widget', 'sync_image_alts' ],
						'description' => 'Operation: list_widgets (read-only), update_widget, batch_update_widgets (atomic 1..20 widgets), update_link, update_atomic_widget, or sync_image_alts.',
					],
					'post_id'     => [
						'type'        => 'integer',
						'description' => 'Target Elementor WordPress post or page ID.',
					],
					'widget_id'   => [
						'type'        => 'string',
						'description' => 'Elementor widget ID (required for update_widget, update_link, and update_atomic_widget).',
					],
					'text'        => [
						'type'        => 'string',
						'description' => 'New text or safe HTML content (for update_widget / update_atomic_widget).',
					],
					'alt'         => [
						'type'        => 'string',
						'description' => 'Image ALT text for Elementor Atomic V4 e-image widgets (update_atomic_widget).',
					],
					'tag'         => [
						'type'        => 'string',
						'enum'        => self::ALLOWED_TAGS,
						'description' => 'Optional HTML tag for heading/icon-box/image-box/wd_title/call-to-action/animated-headline/accordion/toggle/price-table/e-heading widgets (h1-h6, div, span, p).',
					],
					'field'       => [
						'type'        => 'string',
						'description' => 'Target field name for multi-field widgets (e.g. title_text, description_text, subtitle, title, description, button, heading) OR repeater path "<repeater>[<index>].<sub_field>" (e.g. tabs[0].tab_title, icon_list[1].text, features_list[0].item_text).',
					],
					'url'         => [
						'type'        => 'string',
						'description' => 'Target URL (http/https or relative /path) for update_link or update_atomic_widget.',
					],
					'is_external' => [
						'type'        => 'boolean',
						'description' => 'Open link in new tab (for update_link / update_atomic_widget).',
					],
					'nofollow'    => [
						'type'        => 'boolean',
						'description' => 'Add rel="nofollow" to link (for update_link).',
					],
					'dry_run'         => [
						'type'        => 'boolean',
						'description' => 'Preview changes without writing. Defaults to true for sync_image_alts and false for batch_update_widgets.',
					],
					'items'           => [
						'type'        => 'array',
						'description' => 'Array of 1..20 widget update objects for action=batch_update_widgets: [{widget_id, text?, tag?, field?}].',
						'items'       => [
							'type'       => 'object',
							'required'   => [ 'widget_id' ],
							'properties' => [
								'widget_id' => [ 'type' => 'string' ],
								'text'      => [ 'type' => 'string' ],
								'tag'       => [ 'type' => 'string', 'enum' => self::ALLOWED_TAGS ],
								'field'     => [ 'type' => 'string' ],
							],
						],
					],
					'idempotency_key' => [
						'type'        => 'string',
						'description' => 'Optional client-supplied idempotency key (max 64 chars) for action=batch_update_widgets to prevent duplicate execution on retries.',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			]
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action  = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$post_id = (int) ( $args['post_id'] ?? 0 );

		if ( 'list_widgets' === $action ) {
			return $this->list_widgets( $post_id );
		}

		if ( 'update_widget' === $action ) {
			return $this->update_widget( $post_id, $args );
		}

		if ( 'batch_update_widgets' === $action ) {
			return $this->batch_update_widgets( $post_id, $args );
		}

		if ( 'update_link' === $action ) {
			return $this->update_link( $post_id, $args );
		}

		if ( 'update_atomic_widget' === $action ) {
			return $this->update_atomic_widget( $post_id, $args );
		}

		if ( 'sync_image_alts' === $action ) {
			return $this->sync_image_alts( $post_id, $args );
		}

		return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use list_widgets, update_widget, batch_update_widgets, update_link, update_atomic_widget, or sync_image_alts.' );
	}

	/**
	 * @return array|WP_Error
	 */
	private function list_widgets( int $post_id ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$raw_data = (string) get_post_meta( $post->ID, '_elementor_data', true );
		if ( '' === trim( $raw_data ) ) {
			return new WP_Error( 'mcp_no_elementor_data', 'This post does not contain _elementor_data.' );
		}

		$elements = json_decode( $raw_data, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) ) {
			return new WP_Error( 'mcp_invalid_elementor_json', 'Stored _elementor_data JSON could not be parsed.' );
		}

		$widgets = [];
		$this->collect_text_widgets( $elements, $widgets );

		return [
			'post_id'       => $post->ID,
			'title'         => get_the_title( $post ),
			'widget_count'  => count( $widgets ),
			'widgets'       => $widgets,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function update_widget( int $post_id, array $args ) {
		$post = $this->validate_writable_elementor_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$widget_id = isset( $args['widget_id'] ) && is_string( $args['widget_id'] ) ? sanitize_text_field( trim( $args['widget_id'] ) ) : '';
		if ( '' === $widget_id ) {
			return new WP_Error( 'mcp_missing_widget_id', 'widget_id is required for update_widget.' );
		}

		$has_text = array_key_exists( 'text', $args ) && is_string( $args['text'] );
		$has_tag  = array_key_exists( 'tag', $args ) && is_string( $args['tag'] ) && '' !== trim( $args['tag'] );

		if ( ! $has_text && ! $has_tag ) {
			return new WP_Error( 'mcp_no_updates_provided', 'Provide at least one of text or tag to update.' );
		}

		$has_field       = array_key_exists( 'field', $args );
		$requested_field = $has_field && is_string( $args['field'] ) ? trim( $args['field'] ) : '';
		$current         = $this->logger->read_elementor_widget_state( $post->ID, $widget_id, $requested_field );

		if ( null === $current && '' !== $requested_field ) {
			$base = $this->logger->read_elementor_widget_state( $post->ID, $widget_id, '' );
			if ( null !== $base ) {
				$wtype = (string) $base['widget_type'];
				if ( ! Elementor_DOM_Helper::is_valid_widget_field( $wtype, $requested_field ) ) {
					return new WP_Error(
						'mcp_invalid_widget_field',
						sprintf( 'Invalid field "%s" for %s widget.', $requested_field, $wtype )
					);
				}
				return new WP_Error(
					'mcp_repeater_index_out_of_bounds',
					sprintf( 'Repeater field "%s" index is out of bounds or missing on widget "%s".', $requested_field, $widget_id )
				);
			}
		}

		if ( null === $current ) {
			return new WP_Error(
				'mcp_widget_not_found_or_unsupported',
				sprintf( 'Classic text-editable widget "%s" was not found in _elementor_data (or JSON is invalid).', $widget_id )
			);
		}

		$widget_type    = (string) $current['widget_type'];
		$schema         = Elementor_DOM_Helper::get_widget_schema( $widget_type );
		$allowed_fields = null !== $schema && is_array( $schema['fields'] ) ? array_keys( $schema['fields'] ) : [];

		if ( $has_field && '' !== $requested_field && ! Elementor_DOM_Helper::is_valid_widget_field( $widget_type, $requested_field ) ) {
			return new WP_Error(
				'mcp_invalid_widget_field',
				sprintf( 'Invalid field for %s widget. Allowed fields: %s.', $widget_type, implode( ', ', $allowed_fields ) )
			);
		}

		if ( null !== $schema && ! empty( $schema['require_field_on_text_update'] ) && $has_text && '' === $requested_field ) {
			$rep_keys = ! empty( $schema['repeaters'] ) && is_array( $schema['repeaters'] ) ? array_keys( $schema['repeaters'] ) : [];
			$hints    = array_merge( $allowed_fields, array_map( static fn( string $rk ): string => $rk . '[i].sub_field', $rep_keys ) );
			return new WP_Error(
				'mcp_missing_widget_field',
				sprintf( 'For %s widgets, specify "field" (%s) when updating text.', $widget_type, implode( ', ', $hints ) )
			);
		}

		if ( $has_text && ! empty( $current['is_caption_locked'] ) ) {
			return new WP_Error(
				'mcp_image_caption_locked',
				'Image widget caption is bound to the Media Library (caption_source=attachment). Edit it via update_media_alt or the Media Library.'
			);
		}

		if ( $has_text && ! empty( $current['is_dynamic_text'] ) ) {
			return new WP_Error(
				'mcp_dynamic_field_locked',
				'Target field uses an Elementor Dynamic Tag and cannot be overwritten with a static value.'
			);
		}

		$field = (string) $current['field'];

		$old_payload = [
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'field'       => $field,
		];
		$new_payload = [
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'field'       => $field,
		];

		$changed = false;

		if ( $has_text ) {
			$clean_text = $this->sanitize_widget_text( $widget_type, $field, (string) $args['text'] );
			$old_text   = (string) ( $current['text'] ?? '' );

			if ( $clean_text !== $old_text ) {
				$old_payload['text'] = $old_text;
				$new_payload['text'] = $clean_text;
				$changed             = true;
			}
		}

		if ( $has_tag ) {
			$tag_key = null !== $schema ? (string) ( $schema['tag_key'] ?? '' ) : '';
			if ( '' === $tag_key ) {
				return new WP_Error(
					'mcp_tag_not_supported',
					sprintf( 'Widget type "%s" does not support HTML heading tag changes.', $widget_type )
				);
			}

			$clean_tag = sanitize_key( trim( (string) $args['tag'] ) );
			if ( ! in_array( $clean_tag, self::ALLOWED_TAGS, true ) ) {
				return new WP_Error( 'mcp_invalid_tag', 'Allowed tags are h1, h2, h3, h4, h5, h6, div, span, p.' );
			}

			$default_tag = null !== $schema ? (string) ( $schema['default_tag'] ?? 'h2' ) : 'h2';
			$old_tag     = (string) ( $current['tag'] ?? $default_tag );
			if ( $clean_tag !== $old_tag ) {
				$old_payload['tag'] = $old_tag;
				$new_payload['tag'] = $clean_tag;
				$changed            = true;
			}
		}

		if ( ! $changed ) {
			return [
				'post_id'   => $post->ID,
				'widget_id' => $widget_id,
				'status'    => 'unchanged',
			];
		}

		$old_json = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$is_global_tpl = in_array( (string) $post->post_type, [ 'elementor_library', 'cms_block' ], true );
		$risk_level    = $is_global_tpl ? Guard::RISK_HIGH : Guard::RISK_MEDIUM;
		$blast_info    = $is_global_tpl
			? \WP_SEO_MCP\Integrations\Elementor_V2_Service::audit_templates_blast_radius( [ 'post', 'page', 'product' ], $post->ID, 30 )
			: null;

		if ( $this->guard->should_stage_changes( $risk_level, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_elementor_text',
				$post->ID,
				'elementor:widget',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => $risk_level ]
			);

			$staged_resp = [
				'post_id'     => $post->ID,
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'status'      => 'staged_for_approval',
				'log_id'      => $log_id,
				'old_value'   => $old_payload,
				'new_value'   => $new_payload,
			];
			if ( is_array( $blast_info ) ) {
				$staged_resp['blast_radius'] = (int) ( $blast_info['templates'][0]['used_in_count'] ?? 0 );
			}
			return $staged_resp;
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_elementor_text',
				$post->ID,
				'elementor:widget',
				$old_json,
				$new_json,
				[ 'risk_level' => $risk_level ]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'      => $post->ID,
			'widget_id'    => $widget_id,
			'widget_type'  => $widget_type,
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_value'    => $old_payload,
			'new_value'    => $new_payload,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * ویرایش اتمیک و یک‌باره تا ۲۰ ویجت کلاسیک/قالبی در یک صفحه (All-or-Nothing).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function batch_update_widgets( int $post_id, array $args ) {
		$dry_run = ! empty( $args['dry_run'] );

		if ( $dry_run ) {
			$scope_check = $this->guard->require_scope( 'content_write' );
			if ( is_wp_error( $scope_check ) ) {
				return $scope_check;
			}
			$post = $this->guard->validate_post_access( $post_id, false );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		} else {
			$post = $this->validate_writable_elementor_post( $post_id, 'content_write' );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
		}

		$raw_items = isset( $args['items'] ) && is_array( $args['items'] ) ? array_values( $args['items'] ) : [];
		if ( empty( $raw_items ) ) {
			return new WP_Error( 'mcp_missing_batch_items', 'Provide a non-empty "items" array (1..20 widgets) for batch_update_widgets.' );
		}
		if ( count( $raw_items ) > self::MAX_BATCH_ITEMS ) {
			return new WP_Error(
				'mcp_batch_limit_exceeded',
				sprintf( 'Maximum %d widgets allowed per batch_update_widgets call.', self::MAX_BATCH_ITEMS )
			);
		}

		$idempotency_key = isset( $args['idempotency_key'] ) && is_string( $args['idempotency_key'] )
			? substr( sanitize_text_field( trim( $args['idempotency_key'] ) ), 0, 64 )
			: '';

		if ( ! $dry_run && '' !== $idempotency_key ) {
			$existing = $this->logger->find_by_idempotency_key( $idempotency_key );
			if ( is_array( $existing ) && (int) ( $existing['post_id'] ?? 0 ) === $post->ID && 'elementor:widget_batch' === (string) ( $existing['field_key'] ?? '' ) ) {
				return [
					'post_id'           => $post->ID,
					'status'            => 'duplicate_ignored',
					'idempotent_replay' => true,
					'log_id'            => (int) ( $existing['id'] ?? 0 ),
					'existing_status'   => (string) ( $existing['status'] ?? '' ),
				];
			}
		}

		$item_errors   = [];
		$seen_targets  = [];
		$old_items     = [];
		$new_items     = [];
		$unchanged_ids = [];
		$preview       = [];

		foreach ( $raw_items as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => '',
					'code'      => 'mcp_invalid_batch_item',
					'message'   => 'Each batch item must be an object.',
				];
				continue;
			}

			$widget_id = isset( $item['widget_id'] ) && is_string( $item['widget_id'] ) ? sanitize_text_field( trim( $item['widget_id'] ) ) : '';
			if ( '' === $widget_id ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => '',
					'code'      => 'mcp_missing_widget_id',
					'message'   => 'widget_id is required.',
				];
				continue;
			}

			$has_text = array_key_exists( 'text', $item ) && is_string( $item['text'] );
			$has_tag  = array_key_exists( 'tag', $item ) && is_string( $item['tag'] ) && '' !== trim( $item['tag'] );

			if ( ! $has_text && ! $has_tag ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_no_updates_provided',
					'message'   => 'Provide at least one of text or tag to update.',
				];
				continue;
			}

			$has_field       = array_key_exists( 'field', $item );
			$requested_field = $has_field && is_string( $item['field'] ) ? trim( $item['field'] ) : '';
			$current         = $this->logger->read_elementor_widget_state( $post->ID, $widget_id, $requested_field );

			if ( null === $current && '' !== $requested_field ) {
				$base = $this->logger->read_elementor_widget_state( $post->ID, $widget_id, '' );
				if ( null !== $base ) {
					$wtype          = (string) $base['widget_type'];
					$is_valid_field = Elementor_DOM_Helper::is_valid_widget_field( $wtype, $requested_field );
					$item_errors[]  = [
						'index'     => $idx,
						'widget_id' => $widget_id,
						'code'      => $is_valid_field ? 'mcp_repeater_index_out_of_bounds' : 'mcp_invalid_widget_field',
						'message'   => $is_valid_field
							? sprintf( 'Repeater field "%s" index is out of bounds or missing on widget "%s".', $requested_field, $widget_id )
							: sprintf( 'Invalid field "%s" for %s widget.', $requested_field, $wtype ),
					];
					continue;
				}
			}

			if ( null === $current ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_widget_not_found_or_unsupported',
					'message'   => sprintf( 'Editable widget "%s" was not found in _elementor_data (or JSON is invalid).', $widget_id ),
				];
				continue;
			}

			$widget_type    = (string) $current['widget_type'];
			$schema         = Elementor_DOM_Helper::get_widget_schema( $widget_type );
			$allowed_fields = null !== $schema && is_array( $schema['fields'] ) ? array_keys( $schema['fields'] ) : [];

			if ( $has_field && '' !== $requested_field && ! Elementor_DOM_Helper::is_valid_widget_field( $widget_type, $requested_field ) ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_invalid_widget_field',
					'message'   => sprintf( 'Invalid field for %s widget. Allowed fields: %s.', $widget_type, implode( ', ', $allowed_fields ) ),
				];
				continue;
			}

			if ( null !== $schema && ! empty( $schema['require_field_on_text_update'] ) && $has_text && '' === $requested_field ) {
				$rep_keys      = ! empty( $schema['repeaters'] ) && is_array( $schema['repeaters'] ) ? array_keys( $schema['repeaters'] ) : [];
				$hints         = array_merge( $allowed_fields, array_map( static fn( string $rk ): string => $rk . '[i].sub_field', $rep_keys ) );
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_missing_widget_field',
					'message'   => sprintf( 'For %s widgets, specify "field" (%s) when updating text.', $widget_type, implode( ', ', $hints ) ),
				];
				continue;
			}

			if ( $has_text && ! empty( $current['is_caption_locked'] ) ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_image_caption_locked',
					'message'   => 'Image widget caption is bound to the Media Library (caption_source=attachment). Edit it via update_media_alt or the Media Library.',
				];
				continue;
			}

			if ( $has_text && ! empty( $current['is_dynamic_text'] ) ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_dynamic_field_locked',
					'message'   => 'Target field uses an Elementor Dynamic Tag and cannot be overwritten with a static value.',
				];
				continue;
			}

			$field      = (string) $current['field'];
			$target_key = $widget_id . ':' . $field;
			if ( isset( $seen_targets[ $target_key ] ) ) {
				$item_errors[] = [
					'index'     => $idx,
					'widget_id' => $widget_id,
					'code'      => 'mcp_duplicate_batch_target',
					'message'   => sprintf( 'Duplicate update target "%s" in batch.', $target_key ),
				];
				continue;
			}
			$seen_targets[ $target_key ] = true;

			$old_entry = [
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'field'       => $field,
			];
			$new_entry = [
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'field'       => $field,
			];
			$changed   = false;

			if ( $has_text ) {
				$clean_text = $this->sanitize_widget_text( $widget_type, $field, (string) $item['text'] );
				$old_text   = (string) ( $current['text'] ?? '' );
				if ( $clean_text !== $old_text ) {
					$old_entry['text'] = $old_text;
					$new_entry['text'] = $clean_text;
					$changed           = true;
				}
			}

			if ( $has_tag ) {
				$tag_key = null !== $schema ? (string) ( $schema['tag_key'] ?? '' ) : '';
				if ( '' === $tag_key ) {
					$item_errors[] = [
						'index'     => $idx,
						'widget_id' => $widget_id,
						'code'      => 'mcp_tag_not_supported',
						'message'   => sprintf( 'Widget type "%s" does not support HTML heading tag changes.', $widget_type ),
					];
					continue;
				}

				$clean_tag = sanitize_key( trim( (string) $item['tag'] ) );
				if ( ! in_array( $clean_tag, self::ALLOWED_TAGS, true ) ) {
					$item_errors[] = [
						'index'     => $idx,
						'widget_id' => $widget_id,
						'code'      => 'mcp_invalid_tag',
						'message'   => 'Allowed tags are h1, h2, h3, h4, h5, h6, div, span, p.',
					];
					continue;
				}

				$default_tag = null !== $schema ? (string) ( $schema['default_tag'] ?? 'h2' ) : 'h2';
				$old_tag     = (string) ( $current['tag'] ?? $default_tag );
				if ( $clean_tag !== $old_tag ) {
					$old_entry['tag'] = $old_tag;
					$new_entry['tag'] = $clean_tag;
					$changed          = true;
				}
			}

			if ( ! $changed ) {
				$unchanged_ids[] = $widget_id;
				continue;
			}

			$old_items[] = $old_entry;
			$new_items[] = $new_entry;
			$preview[]   = [
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'field'       => $field,
				'old_value'   => $old_entry,
				'new_value'   => $new_entry,
			];
		}

		if ( ! empty( $item_errors ) ) {
			return new WP_Error(
				'mcp_batch_validation_failed',
				sprintf( '%d item(s) failed pre-flight validation; zero changes were written.', count( $item_errors ) ),
				[ 'item_errors' => $item_errors ]
			);
		}

		if ( empty( $new_items ) ) {
			return [
				'post_id'              => $post->ID,
				'status'               => 'unchanged',
				'unchanged_count'      => count( $unchanged_ids ),
				'unchanged_widget_ids' => $unchanged_ids,
			];
		}

		if ( $dry_run ) {
			return [
				'post_id'              => $post->ID,
				'status'               => 'dry_run',
				'would_update_count'   => count( $new_items ),
				'unchanged_count'      => count( $unchanged_ids ),
				'unchanged_widget_ids' => $unchanged_ids,
				'preview'              => $preview,
			];
		}

		$old_json = (string) wp_json_encode( [ 'items' => $old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( [ 'items' => $new_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$meta     = [ 'risk_level' => Guard::RISK_MEDIUM ];
		if ( '' !== $idempotency_key ) {
			$meta['idempotency_key'] = $idempotency_key;
		}

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_elementor_text',
				$post->ID,
				'elementor:widget_batch',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				$meta
			);

			return [
				'post_id'         => $post->ID,
				'status'          => 'staged_for_approval',
				'log_id'          => $log_id,
				'staged_count'    => count( $new_items ),
				'unchanged_count' => count( $unchanged_ids ),
				'old_value'       => [ 'items' => $old_items ],
				'new_value'       => [ 'items' => $new_items ],
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_elementor_text',
				$post->ID,
				'elementor:widget_batch',
				$old_json,
				$new_json,
				$meta
			)
		);

		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'         => $post->ID,
			'status'          => 'applied',
			'log_id'          => $exec['log_id'],
			'updated_count'   => count( $new_items ),
			'unchanged_count' => count( $unchanged_ids ),
			'old_value'       => [ 'items' => $old_items ],
			'new_value'       => [ 'items' => $new_items ],
			'verification'    => $exec['verification'],
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function update_link( int $post_id, array $args ) {
		$post = $this->validate_writable_elementor_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$widget_id = isset( $args['widget_id'] ) && is_string( $args['widget_id'] ) ? sanitize_text_field( trim( $args['widget_id'] ) ) : '';
		$raw_url   = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';

		if ( '' === $widget_id || '' === $raw_url ) {
			return new WP_Error( 'mcp_missing_link_params', 'Both widget_id and url are required for update_link.' );
		}

		$clean_url = $this->sanitize_link_url( $raw_url );
		if ( is_wp_error( $clean_url ) ) {
			return $clean_url;
		}

		$current = $this->logger->read_elementor_widget_state( $post->ID, $widget_id );
		if ( null === $current ) {
			return new WP_Error(
				'mcp_widget_not_found_or_unsupported',
				sprintf( 'Classic widget "%s" was not found in _elementor_data (or JSON is invalid).', $widget_id )
			);
		}

		$widget_type = (string) $current['widget_type'];
		$schema      = Elementor_DOM_Helper::get_widget_schema( $widget_type );
		if ( null === $schema || empty( $schema['supports_link'] ) ) {
			return new WP_Error(
				'mcp_link_not_supported',
				sprintf( 'Widget type "%s" does not support update_link.', $widget_type )
			);
		}

		if ( ! empty( $current['is_dynamic_link'] ) ) {
			return new WP_Error(
				'mcp_dynamic_field_locked',
				'Target field uses an Elementor Dynamic Tag and cannot be overwritten with a static value.'
			);
		}

		$old_is_ext   = (string) ( $current['link_is_external'] ?? '' );
		$old_nofollow = (string) ( $current['link_nofollow'] ?? '' );

		$new_is_ext   = array_key_exists( 'is_external', $args ) ? ( ! empty( $args['is_external'] ) ? 'on' : '' ) : $old_is_ext;
		$new_nofollow = array_key_exists( 'nofollow', $args ) ? ( ! empty( $args['nofollow'] ) ? 'on' : '' ) : $old_nofollow;

		$old_payload = [
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'url'         => (string) ( $current['link_url'] ?? '' ),
			'is_external' => $old_is_ext,
			'nofollow'    => $old_nofollow,
		];
		$new_payload = [
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'url'         => $clean_url,
			'is_external' => $new_is_ext,
			'nofollow'    => $new_nofollow,
		];

		if ( $old_payload === $new_payload ) {
			return [
				'post_id'   => $post->ID,
				'widget_id' => $widget_id,
				'status'    => 'unchanged',
			];
		}

		$old_json = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_elementor_text',
				$post->ID,
				'elementor:link',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			);

			return [
				'post_id'     => $post->ID,
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'status'      => 'staged_for_approval',
				'log_id'      => $log_id,
				'old_value'   => $old_payload,
				'new_value'   => $new_payload,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_elementor_text',
				$post->ID,
				'elementor:link',
				$old_json,
				$new_json,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'      => $post->ID,
			'widget_id'    => $widget_id,
			'widget_type'  => $widget_type,
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_value'    => $old_payload,
			'new_value'    => $new_payload,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function update_atomic_widget( int $post_id, array $args ) {
		$post = $this->validate_writable_elementor_post( $post_id, 'content_write' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$widget_id = isset( $args['widget_id'] ) && is_string( $args['widget_id'] ) ? sanitize_text_field( trim( $args['widget_id'] ) ) : '';
		if ( '' === $widget_id ) {
			return new WP_Error( 'mcp_missing_widget_id', 'widget_id is required for update_atomic_widget.' );
		}

		$raw_url_arg = null;
		if ( array_key_exists( 'url', $args ) && is_string( $args['url'] ) ) {
			$raw_url_arg = $args['url'];
		} elseif ( array_key_exists( 'link_url', $args ) && is_string( $args['link_url'] ) ) {
			$raw_url_arg = $args['link_url'];
		}

		$has_text = array_key_exists( 'text', $args ) && is_string( $args['text'] );
		$has_tag  = array_key_exists( 'tag', $args ) && is_string( $args['tag'] ) && '' !== trim( $args['tag'] );
		$has_link = null !== $raw_url_arg;
		$has_alt  = array_key_exists( 'alt', $args ) && is_string( $args['alt'] );

		if ( ! $has_text && ! $has_tag && ! $has_link && ! $has_alt ) {
			return new WP_Error( 'mcp_no_updates_provided', 'Provide at least one of text, tag, url, or alt to update.' );
		}

		$current = Elementor_V2_Service::read_atomic_widget_state( $post->ID, $widget_id );
		if ( null === $current ) {
			return new WP_Error(
				'mcp_widget_not_found_or_unsupported',
				sprintf( 'Atomic V4 text widget "%s" was not found in _elementor_data.', $widget_id )
			);
		}

		$widget_type = (string) $current['widget_type'];
		$old_payload = [
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
		];
		$new_payload = [
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
		];
		$changed     = false;

		if ( $has_text ) {
			if ( empty( $current['text_editable'] ) ) {
				return new WP_Error(
					'mcp_unsupported_atomic_prop',
					sprintf( 'Atomic text field cannot be edited safely (%s).', $current['text_lock_reason'] ?: 'locked' )
				);
			}

			$clean_text = 'e-button' === $widget_type
				? sanitize_text_field( (string) $args['text'] )
				: ( 'e-heading' === $widget_type ? sanitize_textarea_field( (string) $args['text'] ) : wp_kses_post( (string) $args['text'] ) );

			if ( $clean_text !== (string) ( $current['text'] ?? '' ) ) {
				$old_payload['text'] = (string) ( $current['text'] ?? '' );
				$new_payload['text'] = $clean_text;
				$changed             = true;
			}
		}

		if ( $has_tag ) {
			if ( 'e-heading' !== $widget_type || empty( $current['tag_editable'] ) ) {
				return new WP_Error( 'mcp_tag_not_supported', 'Only e-heading widgets with static tag support tag updates.' );
			}

			$clean_tag = sanitize_key( trim( (string) $args['tag'] ) );
			if ( ! in_array( $clean_tag, self::ALLOWED_TAGS, true ) ) {
				return new WP_Error( 'mcp_invalid_tag', 'Allowed tags are h1, h2, h3, h4, h5, h6, div, span, p.' );
			}

			if ( $clean_tag !== (string) ( $current['tag'] ?? 'h2' ) ) {
				$old_payload['tag'] = (string) ( $current['tag'] ?? 'h2' );
				$new_payload['tag'] = $clean_tag;
				$changed            = true;
			}
		}

		if ( $has_link ) {
			if ( empty( $current['link_supported'] ) ) {
				return new WP_Error( 'mcp_link_not_supported', sprintf( 'Widget type "%s" does not support link updates.', $widget_type ) );
			}
			if ( empty( $current['link_editable'] ) ) {
				return new WP_Error(
					'mcp_dynamic_field_locked',
					sprintf( 'Atomic link uses a dynamic/query destination (%s) and cannot be overwritten.', $current['link_lock_reason'] ?: 'locked' )
				);
			}

			$trimmed_url = trim( (string) $raw_url_arg );
			$clean_url   = '' === $trimmed_url ? '' : Elementor_V2_Service::sanitize_link_url( $trimmed_url );
			if ( is_wp_error( $clean_url ) ) {
				return $clean_url;
			}

			$old_url = (string) ( $current['link_url'] ?? '' );
			$old_ext = (bool) ( $current['link_is_external'] ?? false );
			$new_ext = array_key_exists( 'is_external', $args ) ? (bool) $args['is_external'] : $old_ext;

			if ( $clean_url !== $old_url || $new_ext !== $old_ext ) {
				$old_payload['link_url']    = $old_url;
				$old_payload['is_external'] = $old_ext;
				$new_payload['link_url']    = $clean_url;
				$new_payload['is_external'] = $new_ext;
				$changed                    = true;
			}
		}

		if ( $has_alt ) {
			if ( 'e-image' !== $widget_type || empty( $current['alt_editable'] ) ) {
				return new WP_Error( 'mcp_alt_not_supported', 'Only e-image Atomic V4 widgets with static alt support alt updates.' );
			}
			$clean_alt = sanitize_text_field( (string) $args['alt'] );
			$old_alt   = (string) ( $current['alt'] ?? '' );
			if ( $clean_alt !== $old_alt ) {
				$old_payload['alt'] = $old_alt;
				$new_payload['alt'] = $clean_alt;
				$changed            = true;
			}
		}

		if ( ! $changed ) {
			return [
				'post_id'     => $post->ID,
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'status'      => 'unchanged',
			];
		}

		$old_json = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_elementor_text',
				$post->ID,
				'elementor:atomic',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			);

			return [
				'post_id'     => $post->ID,
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
				'status'      => 'staged_for_approval',
				'log_id'      => $log_id,
				'old_value'   => $old_payload,
				'new_value'   => $new_payload,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_elementor_text',
				$post->ID,
				'elementor:atomic',
				$old_json,
				$new_json,
				[ 'risk_level' => Guard::RISK_MEDIUM ]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'      => $post->ID,
			'widget_id'    => $widget_id,
			'widget_type'  => $widget_type,
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_value'    => $old_payload,
			'new_value'    => $new_payload,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function sync_image_alts( int $post_id, array $args ) {
		$scope_check = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$dry_run = array_key_exists( 'dry_run', $args ) ? (bool) $args['dry_run'] : true;
		$post    = $this->guard->validate_post_access( $post_id, ! $dry_run );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! $dry_run && $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		$inspect = Elementor_V2_Service::inspect_image_alts( $post->ID );
		if ( null === $inspect ) {
			return new WP_Error( 'mcp_no_elementor_data', 'This post does not contain valid _elementor_data.' );
		}

		if ( empty( $inspect['pending_sync'] ) ) {
			if ( ! $dry_run && ! empty( $inspect['has_element_cache'] ) ) {
				Elementor_DOM_Helper::clear_page_cache( $post->ID );
				$inspect['status'] = 'cache_flushed';
				return $inspect;
			}
			$inspect['status'] = $dry_run ? 'dry_run' : 'up_to_date';
			return $inspect;
		}

		if ( $dry_run ) {
			$inspect['status'] = 'dry_run';
			return $inspect;
		}

		$old_items   = [];
		$apply_items = [];
		foreach ( $inspect['pending_sync'] as $item ) {
			$old_items[]   = [
				'widget_id' => $item['widget_id'],
				'alt'       => $item['old_alt'],
			];
			$apply_items[] = [
				'widget_id' => $item['widget_id'],
				'alt'       => $item['new_alt'],
			];
		}

		$old_json = (string) wp_json_encode( [ 'items' => $old_items ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( [ 'items' => $inspect['pending_sync'] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $this->guard->should_stage_changes( Guard::RISK_LOW, $post_id ) ) {
			$log_id = $this->logger->record(
				'edit_elementor_text',
				$post->ID,
				'elementor:alt_sync',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => Guard::RISK_LOW ]
			);

			$inspect['status'] = 'staged_for_approval';
			$inspect['log_id'] = $log_id;
			return $inspect;
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_elementor_text',
				$post->ID,
				'elementor:alt_sync',
				$old_json,
				$new_json,
				[ 'risk_level' => Guard::RISK_LOW ]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		$inspect['status']       = 'applied';
		$inspect['log_id']       = $exec['log_id'];
		$inspect['verification'] = $exec['verification'];
		return $inspect;
	}

	/**
	 * @return \WP_Post|WP_Error
	 */
	private function validate_writable_elementor_post( int $post_id, string $required_scope = 'content_write' ) {
		$scope_check = $this->guard->require_scope( $required_scope );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Write operations are blocked.' );
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'mcp_capability_denied', 'Bound user does not have permission to edit this post.' );
		}

		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		return $post;
	}

	private function collect_text_widgets( array $elements, array &$widgets ): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}

			$el_type        = (string) ( $el['elType'] ?? '' );
			$widget_type    = (string) ( $el['widgetType'] ?? '' );
			$effective_type = in_array( $el_type, self::ATOMIC_TEXT_WIDGETS, true ) ? $el_type : $widget_type;
			$widget_id      = (string) ( $el['id'] ?? '' );
			$settings       = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];

			if ( '' !== $widget_id && ( 'widget' === $el_type || in_array( $effective_type, self::ATOMIC_TEXT_WIDGETS, true ) ) ) {
				$classic = $this->extract_classic_widget_entry( $widget_id, $effective_type, $settings );
				if ( null !== $classic ) {
					$widgets[] = $classic;
				} else {
					$readonly = $this->extract_atomic_or_theme_entry( $widget_id, $effective_type, $settings );
					if ( null !== $readonly ) {
						$widgets[] = $readonly;
					}
				}
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->collect_text_widgets( $el['elements'], $widgets );
			}
		}
	}

	private function extract_classic_widget_entry( string $widget_id, string $widget_type, array $settings ): ?array {
		$schema = Elementor_DOM_Helper::get_widget_schema( $widget_type );
		if ( null === $schema ) {
			return null;
		}

		$dynamic = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : [];
		$link    = isset( $settings['link'] ) && is_array( $settings['link'] ) ? $settings['link'] : [];

		$fields         = [];
		$is_dyn_text    = false;
		$dynamic_fields = [];

		foreach ( array_keys( (array) ( $schema['fields'] ?? [] ) ) as $field_key ) {
			if ( isset( $settings[ $field_key ] ) && is_array( $settings[ $field_key ] ) && isset( $settings[ $field_key ]['$$type'] ) ) {
				return null; // Atomic-style typed value -> fallback to atomic/read-only handler
			}
			$fields[ $field_key ] = isset( $settings[ $field_key ] ) && is_scalar( $settings[ $field_key ] )
				? (string) $settings[ $field_key ]
				: '';
			if ( ! empty( $dynamic[ $field_key ] ) ) {
				$is_dyn_text      = true;
				$dynamic_fields[] = $field_key;
			}
		}

		$repeaters = isset( $schema['repeaters'] ) && is_array( $schema['repeaters'] ) ? $schema['repeaters'] : [];
		foreach ( $repeaters as $rkey => $sub_map ) {
			if ( ! isset( $settings[ $rkey ] ) || ! is_array( $settings[ $rkey ] ) || ! is_array( $sub_map ) ) {
				continue;
			}
			$parent_dyn = ! empty( $dynamic[ $rkey ] );
			foreach ( $settings[ $rkey ] as $idx => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$item_dyn = isset( $item['__dynamic__'] ) && is_array( $item['__dynamic__'] ) ? $item['__dynamic__'] : [];
				foreach ( array_keys( $sub_map ) as $sub_field ) {
					if ( isset( $item[ $sub_field ] ) && is_array( $item[ $sub_field ] ) && isset( $item[ $sub_field ]['$$type'] ) ) {
						continue;
					}
					$path            = "{$rkey}[{$idx}].{$sub_field}";
					$fields[ $path ] = isset( $item[ $sub_field ] ) && is_scalar( $item[ $sub_field ] ) ? (string) $item[ $sub_field ] : '';
					if ( $parent_dyn || ! empty( $item_dyn[ $sub_field ] ) ) {
						$is_dyn_text      = true;
						$dynamic_fields[] = $path;
					}
				}
			}
		}

		$tag_key = (string) ( $schema['tag_key'] ?? '' );
		if ( '' !== $tag_key ) {
			if ( isset( $settings[ $tag_key ] ) && is_array( $settings[ $tag_key ] ) && isset( $settings[ $tag_key ]['$$type'] ) ) {
				return null;
			}
			$fields[ $tag_key ] = isset( $settings[ $tag_key ] ) && is_string( $settings[ $tag_key ] ) && '' !== trim( $settings[ $tag_key ] )
				? $settings[ $tag_key ]
				: (string) ( $schema['default_tag'] ?? '' );
		}

		$is_caption_locked = ( 'image' === $widget_type && Elementor_DOM_Helper::is_image_caption_locked( $settings ) );

		$entry = [
			'widget_id'       => $widget_id,
			'widget_type'     => $widget_type,
			'editable'        => ! $is_caption_locked,
			'fields'          => $fields,
			'link_url'        => (string) ( $link['url'] ?? '' ),
			'is_dynamic_text' => $is_dyn_text,
			'is_dynamic_link' => ! empty( $dynamic['link'] ),
		];
		if ( ! empty( $dynamic_fields ) ) {
			$entry['dynamic_fields'] = $dynamic_fields;
		}
		if ( $is_caption_locked ) {
			$entry['lock_reason'] = 'caption_source=attachment (edit via update_media_alt or Media Library)';
		}

		return $entry;
	}

	private function extract_atomic_or_theme_entry( string $widget_id, string $widget_type, array $settings ): ?array {
		$is_atomic_type = in_array( $widget_type, self::ATOMIC_TEXT_WIDGETS, true );
		if ( $is_atomic_type ) {
			$settings_obj = json_decode( (string) wp_json_encode( $settings ), false );
			$info         = Elementor_V2_Service::inspect_atomic_node(
				$widget_id,
				$widget_type,
				is_object( $settings_obj ) ? $settings_obj : (object) []
			);

			$fields = [
				$info['field'] => $info['text'],
			];
			if ( 'e-heading' === $widget_type ) {
				$fields['tag'] = $info['tag'];
			}

			$reasons = array_values( array_filter( [ $info['text_lock_reason'], $info['link_lock_reason'] ] ) );
			$entry   = [
				'widget_id'      => $widget_id,
				'widget_type'    => $widget_type,
				'editable'       => (bool) $info['editable'],
				'text_editable'  => (bool) $info['text_editable'],
				'text_prop_type' => $info['text_prop_type'],
				'fields'         => $fields,
				'link_url'       => $info['link_url'],
				'link_editable'  => (bool) $info['link_editable'],
			];

			if ( $info['editable'] ) {
				$entry['editable_via'] = 'update_atomic_widget';
			}
			if ( ! empty( $reasons ) ) {
				$entry['lock_reason'] = implode( '; ', $reasons );
			}

			return $entry;
		}

		$is_theme_title = 'wd_title' === $widget_type;
		$has_typed_prop = false;

		$fields = [];
		foreach ( [ 'title', 'paragraph', 'text', 'editor', 'title_text' ] as $key ) {
			if ( isset( $settings[ $key ] ) ) {
				if ( is_array( $settings[ $key ] ) && isset( $settings[ $key ]['$$type'] ) ) {
					$has_typed_prop = true;
					$val            = $this->unwrap_typed_value( $settings[ $key ] );
					if ( '' !== $val ) {
						$fields[ $key ] = $val;
					}
				} elseif ( is_string( $settings[ $key ] ) && '' !== trim( $settings[ $key ] ) ) {
					$fields[ $key ] = $settings[ $key ];
				}
			}
		}

		if ( ! $is_atomic_type && ! $is_theme_title && ! $has_typed_prop ) {
			return null;
		}

		foreach ( [ 'tag', 'header_size', 'title_tag' ] as $tag_key ) {
			if ( isset( $settings[ $tag_key ] ) ) {
				$t_val = $this->unwrap_typed_value( $settings[ $tag_key ] );
				if ( '' !== $t_val ) {
					$fields['tag'] = $t_val;
					break;
				}
			}
		}

		if ( empty( $fields ) ) {
			return null;
		}

		return [
			'widget_id'        => $widget_id,
			'widget_type'      => $widget_type,
			'editable'         => false,
			'read_only_reason' => 'atomic_or_theme_widget',
			'fields'           => $fields,
		];
	}

	/**
	 * @param mixed $val
	 */
	private function unwrap_typed_value( $val ): string {
		if ( is_string( $val ) || is_numeric( $val ) ) {
			return (string) $val;
		}
		if ( is_array( $val ) && array_key_exists( 'value', $val ) ) {
			return $this->unwrap_typed_value( $val['value'] );
		}
		return '';
	}

	private function sanitize_widget_text( string $widget_type, string $field, string $raw_text ): string {
		$sanitizer = Elementor_DOM_Helper::get_field_sanitizer( $widget_type, $field );

		if ( 'text' === $sanitizer ) {
			return sanitize_text_field( $raw_text );
		}

		if ( 'textarea' === $sanitizer ) {
			return sanitize_textarea_field( $raw_text );
		}

		return wp_kses_post( $raw_text );
	}

	/**
	 * @return string|WP_Error
	 */
	private function sanitize_link_url( string $raw_url ) {
		$trimmed = trim( $raw_url );
		if ( '' === $trimmed ) {
			return new WP_Error( 'mcp_invalid_url', 'URL cannot be empty.' );
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Control characters in URL are forbidden.' );
		}

		if ( 0 === strpos( $trimmed, '/\\' ) || 0 === strpos( $trimmed, '\\' ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Backslash-prefixed URL path is forbidden.' );
		}

		if ( 0 === stripos( $trimmed, 'javascript:' ) || 0 === stripos( $trimmed, 'data:' ) || 0 === stripos( $trimmed, 'vbscript:' ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Unsafe URL protocol (javascript:/data:/vbscript:) is forbidden.' );
		}

		if ( 0 === strpos( $trimmed, '/' ) && 0 !== strpos( $trimmed, '//' ) ) {
			$clean_rel = esc_url_raw( $trimmed );
			return '' !== $clean_rel ? $clean_rel : new WP_Error( 'mcp_invalid_url', 'Invalid relative URL path.' );
		}

		$clean  = esc_url_raw( $trimmed );
		$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
		if ( '' === $clean || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error( 'mcp_invalid_url', 'URL must be a valid http/https URL or a relative path starting with "/".' );
		}

		return $clean;
	}
}
