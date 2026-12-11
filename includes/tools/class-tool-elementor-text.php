<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Elementor_Text {

	private const ALLOWED_TAGS        = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ];
	private const LINK_WIDGET_TYPES   = [ 'button', 'heading', 'icon-box', 'image-box' ];
	private const ATOMIC_TEXT_WIDGETS = [ 'e-heading', 'e-paragraph', 'e-button' ];

	private Guard $guard;
	private Audit_Logger $logger;

	public function __construct( Guard $guard, Audit_Logger $logger ) {
		$this->guard  = $guard;
		$this->logger = $logger;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'edit_elementor_text',
			'Lightweight and safe tool to list Elementor text widgets (including read-only Atomic V4 and wd_title), or safely update ONLY text, heading tag, or widget link on classic Elementor widgets with dynamic-tag and edit-lock protection.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'post_id' ],
				'properties' => [
					'action'      => [
						'type'        => 'string',
						'enum'        => [ 'list_widgets', 'update_widget', 'update_link', 'update_atomic_widget', 'sync_image_alts' ],
						'description' => 'Operation: list_widgets (read-only), update_widget, update_link, update_atomic_widget, or sync_image_alts.',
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
						'description' => 'Optional HTML tag for heading/icon-box/image-box/e-heading widgets (h1-h6, div, span, p).',
					],
					'field'       => [
						'type'        => 'string',
						'enum'        => [ 'title_text', 'description_text' ],
						'description' => 'Target field for multi-field classic widgets (icon-box, image-box).',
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
					'dry_run'     => [
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'For sync_image_alts: preview changes without writing (default true).',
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

		if ( 'update_link' === $action ) {
			return $this->update_link( $post_id, $args );
		}

		if ( 'update_atomic_widget' === $action ) {
			return $this->update_atomic_widget( $post_id, $args );
		}

		if ( 'sync_image_alts' === $action ) {
			return $this->sync_image_alts( $post_id, $args );
		}

		return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use list_widgets, update_widget, update_link, update_atomic_widget, or sync_image_alts.' );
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
		$requested_field = $has_field && is_string( $args['field'] ) ? sanitize_key( $args['field'] ) : '';
		$current         = $this->logger->read_elementor_widget_state( $post->ID, $widget_id, $requested_field );

		if ( null === $current ) {
			return new WP_Error(
				'mcp_widget_not_found_or_unsupported',
				sprintf( 'Classic text-editable widget "%s" was not found in _elementor_data (or JSON is invalid).', $widget_id )
			);
		}

		$widget_type = (string) $current['widget_type'];

		if ( in_array( $widget_type, [ 'icon-box', 'image-box' ], true ) ) {
			if ( $has_field && ! in_array( $requested_field, [ 'title_text', 'description_text' ], true ) ) {
				return new WP_Error(
					'mcp_invalid_widget_field',
					sprintf( 'Invalid field for %s widget. Use "title_text" or "description_text".', $widget_type )
				);
			}
			if ( $has_text && '' === $requested_field ) {
				return new WP_Error(
					'mcp_missing_widget_field',
					sprintf( 'For %s widgets, specify "field" ("title_text" or "description_text") when updating text.', $widget_type )
				);
			}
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
			if ( ! in_array( $widget_type, [ 'heading', 'icon-box', 'image-box' ], true ) ) {
				return new WP_Error(
					'mcp_tag_not_supported',
					sprintf( 'Widget type "%s" does not support HTML heading tag changes.', $widget_type )
				);
			}

			$clean_tag = sanitize_key( trim( (string) $args['tag'] ) );
			if ( ! in_array( $clean_tag, self::ALLOWED_TAGS, true ) ) {
				return new WP_Error( 'mcp_invalid_tag', 'Allowed tags are h1, h2, h3, h4, h5, h6, div, span, p.' );
			}

			$old_tag = (string) ( $current['tag'] ?? ( 'heading' === $widget_type ? 'h2' : 'h3' ) );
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

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'edit_elementor_text',
				$post->ID,
				'elementor:widget',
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

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post->ID );
		}

		$saved = $this->logger->update_elementor_widget_text( $post->ID, $new_payload );
		if ( ! $saved ) {
			return new WP_Error( 'mcp_elementor_save_failed', 'Failed to safely update Elementor widget text.' );
		}

		$log_id = $this->logger->record(
			'edit_elementor_text',
			$post->ID,
			'elementor:widget',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => Guard::RISK_MEDIUM ]
		);

		return [
			'post_id'     => $post->ID,
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'status'      => 'applied',
			'log_id'      => $log_id,
			'old_value'   => $old_payload,
			'new_value'   => $new_payload,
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
		if ( ! in_array( $widget_type, self::LINK_WIDGET_TYPES, true ) ) {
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

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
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

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post->ID );
		}

		$saved = $this->logger->update_elementor_widget_link( $post->ID, $new_payload );
		if ( ! $saved ) {
			return new WP_Error( 'mcp_elementor_save_failed', 'Failed to safely update Elementor widget link.' );
		}

		$log_id = $this->logger->record(
			'edit_elementor_text',
			$post->ID,
			'elementor:link',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => Guard::RISK_MEDIUM ]
		);

		return [
			'post_id'     => $post->ID,
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'status'      => 'applied',
			'log_id'      => $log_id,
			'old_value'   => $old_payload,
			'new_value'   => $new_payload,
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

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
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

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post->ID );
		}

		$saved = Elementor_V2_Service::apply_atomic_widget_update( $post->ID, $new_payload );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( ! $saved ) {
			return new WP_Error( 'mcp_elementor_save_failed', 'Failed to safely update Atomic V4 widget.' );
		}

		$log_id = $this->logger->record(
			'edit_elementor_text',
			$post->ID,
			'elementor:atomic',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => Guard::RISK_MEDIUM ]
		);

		return [
			'post_id'     => $post->ID,
			'widget_id'   => $widget_id,
			'widget_type' => $widget_type,
			'status'      => 'applied',
			'log_id'      => $log_id,
			'old_value'   => $old_payload,
			'new_value'   => $new_payload,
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

		if ( $this->guard->should_stage_changes( Guard::RISK_LOW ) ) {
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

		if ( function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post->ID );
		}

		if ( ! Elementor_V2_Service::apply_alt_sync( $post->ID, $apply_items ) ) {
			return new WP_Error( 'mcp_elementor_save_failed', 'Failed to sync Elementor image alt texts.' );
		}

		$log_id = $this->logger->record(
			'edit_elementor_text',
			$post->ID,
			'elementor:alt_sync',
			$old_json,
			$new_json,
			Audit_Logger::STATUS_APPLIED,
			[ 'risk_level' => Guard::RISK_LOW ]
		);

		$inspect['status'] = 'applied';
		$inspect['log_id'] = $log_id;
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
		$dynamic = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : [];
		$link    = isset( $settings['link'] ) && is_array( $settings['link'] ) ? $settings['link'] : [];

		$text_key = '';
		$fields   = null;

		switch ( $widget_type ) {
			case 'heading':
				if ( isset( $settings['title']['$$type'] ) ) {
					return null; // Atomic-style typed value -> handle as read-only
				}
				$text_key = 'title';
				$fields   = [
					'title'       => (string) ( $settings['title'] ?? '' ),
					'header_size' => ! empty( $settings['header_size'] ) ? (string) $settings['header_size'] : 'h2',
				];
				break;

			case 'text-editor':
				if ( isset( $settings['editor']['$$type'] ) ) {
					return null;
				}
				$text_key = 'editor';
				$fields   = [
					'editor' => (string) ( $settings['editor'] ?? '' ),
				];
				break;

			case 'button':
				if ( isset( $settings['text']['$$type'] ) ) {
					return null;
				}
				$text_key = 'text';
				$fields   = [
					'text' => (string) ( $settings['text'] ?? '' ),
				];
				break;

			case 'icon-box':
			case 'image-box':
				$text_key = 'title_text';
				$fields   = [
					'title_text'       => (string) ( $settings['title_text'] ?? '' ),
					'description_text' => (string) ( $settings['description_text'] ?? '' ),
					'title_size'       => ! empty( $settings['title_size'] ) ? (string) $settings['title_size'] : 'h3',
				];
				break;

			default:
				return null;
		}

		$is_dyn_text = ! empty( $dynamic[ $text_key ] );
		if ( in_array( $widget_type, [ 'icon-box', 'image-box' ], true ) && ! empty( $dynamic['description_text'] ) ) {
			$is_dyn_text = true;
		}

		return [
			'widget_id'       => $widget_id,
			'widget_type'     => $widget_type,
			'editable'        => true,
			'fields'          => $fields,
			'link_url'        => (string) ( $link['url'] ?? '' ),
			'is_dynamic_text' => $is_dyn_text,
			'is_dynamic_link' => ! empty( $dynamic['link'] ),
		];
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
		if ( 'button' === $widget_type ) {
			return sanitize_text_field( $raw_text );
		}

		if ( 'heading' === $widget_type || 'title_text' === $field ) {
			return sanitize_textarea_field( $raw_text );
		}

		return wp_kses_post( $raw_text );
	}

	/**
	 * @return string|WP_Error
	 */
	private function sanitize_link_url( string $raw_url ) {
		if ( 0 === stripos( $raw_url, 'javascript:' ) || 0 === stripos( $raw_url, 'data:' ) ) {
			return new WP_Error( 'mcp_unsafe_url', 'Unsafe URL protocol (javascript:/data:) is forbidden.' );
		}

		if ( 0 === strpos( $raw_url, '/' ) && 0 !== strpos( $raw_url, '//' ) ) {
			$clean_rel = esc_url_raw( $raw_url );
			return '' !== $clean_rel ? $clean_rel : new WP_Error( 'mcp_invalid_url', 'Invalid relative URL path.' );
		}

		$clean  = esc_url_raw( $raw_url );
		$scheme = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) ) : '';
		if ( '' === $clean || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new WP_Error( 'mcp_invalid_url', 'URL must be a valid http/https URL or a relative path starting with "/".' );
		}

		return $clean;
	}
}
