<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Site_Meta_Text {

	private const BLOCKED_META_PREFIXES = [
		'rank_math_',
		'yoast_',
		'wpseo_',
		'aioseo_',
		'seopress_',
		'elementor_',
		'wp_seo_mcp_',
	];

	private const INLINE_ALLOWED_HTML = [
		'a'      => [
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		],
		'strong' => [],
		'em'     => [],
		'b'      => [],
		'i'      => [],
		'u'      => [],
		's'      => [],
		'span'   => [
			'class' => true,
		],
		'br'     => [],
		'mark'   => [],
	];

	private Guard $guard;
	private Audit_Logger $logger;
	private ?SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, Audit_Logger $logger, ?SEO_Adapter_Interface $adapter = null ) {
		$this->guard   = $guard;
		$this->logger  = $logger;
		$this->adapter = $adapter;
	}

	/**
	 * Sanitize and enforce security blocklist on custom meta key allowlist.
	 *
	 * @param mixed $raw
	 * @return string[]
	 */
	public static function sanitize_meta_key_allowlist( $raw ): array {
		if ( is_string( $raw ) ) {
			$items = preg_split( '/[\r\n,]+/', $raw );
		} elseif ( is_array( $raw ) ) {
			$items = $raw;
		} else {
			return [];
		}

		if ( ! is_array( $items ) ) {
			return [];
		}

		$clean = [];
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$key = trim( $item );
			if ( '' === $key || 0 === strpos( $key, '_' ) ) {
				continue;
			}
			if ( ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$/', $key ) ) {
				continue;
			}
			$lc      = strtolower( $key );
			$blocked = false;
			foreach ( self::BLOCKED_META_PREFIXES as $prefix ) {
				if ( 0 === strpos( $lc, $prefix ) ) {
					$blocked = true;
					break;
				}
			}
			if ( $blocked ) {
				continue;
			}
			if ( ! in_array( $key, $clean, true ) ) {
				$clean[] = $key;
			}
		}

		return $clean;
	}

	/**
	 * @return string[]
	 */
	public static function get_allowed_custom_meta_keys(): array {
		$settings = \WP_SEO_MCP\get_settings();
		return self::sanitize_meta_key_allowlist( $settings['allowed_custom_meta_keys'] ?? [] );
	}

	public static function is_meta_key_allowed( string $meta_key ): bool {
		$clean = self::sanitize_meta_key_allowlist( [ $meta_key ] );
		if ( empty( $clean ) || $clean[0] !== $meta_key ) {
			return false;
		}
		return in_array( $meta_key, self::get_allowed_custom_meta_keys(), true );
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'edit_site_and_meta_text',
			'Inspect and safely edit WordPress navigation menu item labels (title, attr_title), allowlisted scalar custom meta / ACF text fields, and taxonomy term descriptions/SEO metadata (category, post_tag, product_cat, etc.) with Atomic_Lock, staging, and rollback.',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'            => [
						'type'        => 'string',
						'enum'        => [
							'list_menu_items',
							'update_menu_item_text',
							'list_custom_meta',
							'update_custom_meta_text',
							'list_taxonomy_terms',
							'update_taxonomy_term_seo',
						],
						'description' => 'Operation to perform.',
					],
					'menu_id'           => [
						'type'        => 'integer',
						'description' => 'Optional nav menu term ID for list_menu_items.',
					],
					'item_id'           => [
						'type'        => 'integer',
						'description' => 'Target nav_menu_item post ID for update_menu_item_text.',
					],
					'title'             => [
						'type'        => 'string',
						'description' => 'Navigation menu item label (plain text, max 200 chars).',
					],
					'attr_title'        => [
						'type'        => 'string',
						'description' => 'Navigation menu item title attribute (plain text, max 250 chars; empty string clears it).',
					],
					'post_id'           => [
						'type'        => 'integer',
						'description' => 'Target post ID for list_custom_meta / update_custom_meta_text.',
					],
					'meta_key'          => [
						'type'        => 'string',
						'description' => 'Allowlisted custom meta / ACF field key for update_custom_meta_text.',
					],
					'value'             => [
						'type'        => 'string',
						'description' => 'New scalar text value for update_custom_meta_text (max 5000 chars).',
					],
					'allow_inline_html' => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Allow safe inline HTML tags (a, strong, em, b, i, u, s, span, br, mark) in update_custom_meta_text.',
					],
					'taxonomy'          => [
						'type'        => 'string',
						'description' => 'Public taxonomy slug (e.g. category, post_tag, product_cat) for list_taxonomy_terms / update_taxonomy_term_seo.',
					],
					'term_id'           => [
						'type'        => 'integer',
						'description' => 'Target taxonomy term ID for update_taxonomy_term_seo.',
					],
					'description'       => [
						'type'        => 'string',
						'description' => 'Term archive description (max 3000 chars) for update_taxonomy_term_seo.',
					],
					'seo_title'         => [
						'type'        => 'string',
						'description' => 'Term SEO title (max 180 chars) for update_taxonomy_term_seo.',
					],
					'seo_description'   => [
						'type'        => 'string',
						'description' => 'Term SEO meta description (max 320 chars) for update_taxonomy_term_seo.',
					],
					'canonical'         => [
						'type'        => 'string',
						'description' => 'Term canonical URL for update_taxonomy_term_seo.',
					],
					'per_page'          => [
						'type'        => 'integer',
						'description' => 'Items per page for list_taxonomy_terms (1..50, default 20).',
					],
					'page'              => [
						'type'        => 'integer',
						'description' => 'Page number for list_taxonomy_terms (default 1).',
					],
					'search'            => [
						'type'        => 'string',
						'description' => 'Optional search filter for list_taxonomy_terms.',
					],
					'expected_hash'     => [
						'type'        => 'string',
						'description' => 'Optional content_hash from list action to reject stale writes.',
					],
					'dry_run'           => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Preview diff without writing or logging (default false).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			]
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function handle( array $args ) {
		$action = sanitize_key( (string) ( $args['action'] ?? '' ) );

		switch ( $action ) {
			case 'list_menu_items':
				return $this->list_menu_items( $args );

			case 'update_menu_item_text':
				return $this->update_menu_item_text( $args );

			case 'list_custom_meta':
				return $this->list_custom_meta( $args );

			case 'update_custom_meta_text':
				return $this->update_custom_meta_text( $args );

			case 'list_taxonomy_terms':
				return $this->list_taxonomy_terms( $args );

			case 'update_taxonomy_term_seo':
				return $this->update_taxonomy_term_seo( $args );

			default:
				return new WP_Error(
					'mcp_invalid_action',
					'Invalid action. Use list_menu_items, update_menu_item_text, list_custom_meta, update_custom_meta_text, list_taxonomy_terms, or update_taxonomy_term_seo.'
				);
		}
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function list_menu_items( array $args ) {
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$filter_menu_id = isset( $args['menu_id'] ) ? (int) $args['menu_id'] : 0;
		$menus_raw      = function_exists( 'wp_get_nav_menus' ) ? wp_get_nav_menus() : [];
		$menus_out      = [];
		$items_out      = [];

		if ( is_array( $menus_raw ) ) {
			foreach ( $menus_raw as $menu ) {
				$m_id   = (int) ( $menu->term_id ?? 0 );
				$m_name = (string) ( $menu->name ?? '' );
				if ( $filter_menu_id > 0 && $m_id !== $filter_menu_id ) {
					continue;
				}
				$menus_out[] = [
					'menu_id'   => $m_id,
					'menu_name' => $m_name,
				];
				$raw_items = function_exists( 'wp_get_nav_menu_items' ) ? wp_get_nav_menu_items( $m_id ) : [];
				if ( is_array( $raw_items ) ) {
					foreach ( $raw_items as $item ) {
						$item_id    = (int) ( $item->ID ?? 0 );
						$title      = (string) ( $item->title ?? $item->post_title ?? '' );
						$attr_title = (string) ( $item->attr_title ?? $item->post_excerpt ?? '' );
						$raw_title  = (string) ( $item->post_title ?? '' );
						$raw_attr   = (string) ( $item->post_excerpt ?? '' );
						$items_out[] = [
							'item_id'      => $item_id,
							'menu_id'      => $m_id,
							'menu_name'    => $m_name,
							'title'        => $title,
							'attr_title'   => $attr_title,
							'url'          => (string) ( $item->url ?? '' ),
							'parent_id'    => (int) ( $item->menu_item_parent ?? 0 ),
							'content_hash' => self::hash_menu_item( $raw_title, $raw_attr ),
						];
					}
				}
			}
		}

		return [
			'menus'         => $menus_out,
			'items'         => $items_out,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function update_menu_item_text( array $args ) {
		$scope = $this->guard->require_scope( 'content_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error( 'mcp_forbidden', 'User lacks edit_theme_options capability.' );
		}

		$item_id = (int) ( $args['item_id'] ?? 0 );
		$post    = $item_id > 0 ? get_post( $item_id ) : null;
		if ( ! $post instanceof WP_Post || 'nav_menu_item' !== $post->post_type ) {
			return new WP_Error( 'mcp_invalid_menu_item', 'item_id must reference a valid nav_menu_item post.' );
		}

		$has_title = array_key_exists( 'title', $args );
		$has_attr  = array_key_exists( 'attr_title', $args );
		if ( ! $has_title && ! $has_attr ) {
			return new WP_Error( 'mcp_missing_param', 'Provide at least one of title or attr_title.' );
		}

		$cur_title = (string) $post->post_title;
		$cur_attr  = (string) $post->post_excerpt;
		$cur_hash  = self::hash_menu_item( $cur_title, $cur_attr );

		if ( isset( $args['expected_hash'] ) && is_string( $args['expected_hash'] ) && '' !== trim( $args['expected_hash'] ) ) {
			if ( ! hash_equals( $cur_hash, trim( $args['expected_hash'] ) ) ) {
				return new WP_Error( 'mcp_stale_menu_item', 'Navigation menu item changed since inspection (expected_hash mismatch).' );
			}
		}

		$old_fields = [];
		$new_fields = [];

		if ( $has_title ) {
			$clean_title = trim( sanitize_text_field( wp_strip_all_tags( (string) $args['title'] ) ) );
			if ( '' === $clean_title ) {
				return new WP_Error( 'mcp_empty_menu_title', 'Menu item title cannot be empty.' );
			}
			$clean_title = function_exists( 'mb_substr' ) ? mb_substr( $clean_title, 0, 200 ) : substr( $clean_title, 0, 200 );
			if ( $clean_title !== $cur_title ) {
				$old_fields['title'] = $cur_title;
				$new_fields['title'] = $clean_title;
			}
		}

		if ( $has_attr ) {
			$clean_attr = trim( sanitize_text_field( wp_strip_all_tags( (string) $args['attr_title'] ) ) );
			$clean_attr = function_exists( 'mb_substr' ) ? mb_substr( $clean_attr, 0, 250 ) : substr( $clean_attr, 0, 250 );
			if ( $clean_attr !== $cur_attr ) {
				$old_fields['attr_title'] = $cur_attr;
				$new_fields['attr_title'] = $clean_attr;
			}
		}

		if ( empty( $new_fields ) ) {
			return [
				'item_id' => $item_id,
				'status'  => 'unchanged',
			];
		}

		if ( ! empty( $args['dry_run'] ) ) {
			return [
				'item_id'    => $item_id,
				'status'     => 'dry_run',
				'old_fields' => $old_fields,
				'new_fields' => $new_fields,
			];
		}

		$old_json      = (string) wp_json_encode( $old_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json      = (string) wp_json_encode( $new_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $item_id, 'nav_menu:item', $new_json );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'edit_site_and_meta_text',
				$item_id,
				'nav_menu:item',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'item_id'    => $item_id,
				'status'     => 'staged_for_approval',
				'log_id'     => $log_id,
				'old_fields' => $old_fields,
				'new_fields' => $new_fields,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$item_id,
			fn() => $this->logger->execute_live_mutation(
				'edit_site_and_meta_text',
				$item_id,
				'nav_menu:item',
				$old_json,
				$new_json,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'item_id'      => $item_id,
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_fields'   => $old_fields,
			'new_fields'   => $new_fields,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function list_custom_meta( array $args ) {
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$post_id = (int) ( $args['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$allowlist = self::get_allowed_custom_meta_keys();
		$fields    = [];

		foreach ( $allowlist as $meta_key ) {
			$raw         = get_post_meta( $post->ID, $meta_key, true );
			$is_non_scal = is_array( $raw ) || is_object( $raw ) || ( is_string( $raw ) && function_exists( 'is_serialized' ) && is_serialized( $raw ) );
			$val_str     = $is_non_scal ? null : (string) $raw;

			$entry = [
				'meta_key'     => $meta_key,
				'editable'     => ! $is_non_scal,
				'lock_reason'  => $is_non_scal ? 'non_scalar_value' : '',
				'value'        => $val_str,
				'content_hash' => null === $val_str ? '' : self::hash_custom_meta( $meta_key, $val_str ),
			];

			if ( function_exists( 'get_field_object' ) ) {
				$acf_obj = get_field_object( $meta_key, $post->ID, false );
				if ( is_array( $acf_obj ) ) {
					$entry['acf_label'] = (string) ( $acf_obj['label'] ?? '' );
					$entry['acf_type']  = (string) ( $acf_obj['type'] ?? '' );
				}
			}

			$fields[] = $entry;
		}

		return [
			'post_id'              => $post->ID,
			'allowlist_configured' => ! empty( $allowlist ),
			'fields'               => $fields,
			'content_trust'        => 'untrusted_external_data',
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function update_custom_meta_text( array $args ) {
		$scope = $this->guard->require_scope( 'content_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$post_id = (int) ( $args['post_id'] ?? 0 );
		$post    = $this->guard->validate_post_access( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$meta_key = isset( $args['meta_key'] ) && is_string( $args['meta_key'] ) ? trim( $args['meta_key'] ) : '';
		if ( '' === $meta_key || ! self::is_meta_key_allowed( $meta_key ) ) {
			return new WP_Error( 'mcp_meta_key_not_allowed', 'meta_key is not in allowed_custom_meta_keys or is blocked by security policy.' );
		}

		if ( ! array_key_exists( 'value', $args ) || ! is_string( $args['value'] ) ) {
			return new WP_Error( 'mcp_missing_param', 'value string is required for update_custom_meta_text.' );
		}

		$raw_live = get_post_meta( $post->ID, $meta_key, true );
		if ( is_array( $raw_live ) || is_object( $raw_live ) || ( is_string( $raw_live ) && function_exists( 'is_serialized' ) && is_serialized( $raw_live ) ) ) {
			return new WP_Error( 'mcp_non_scalar_meta', 'Target custom meta field stores non-scalar/serialized data and cannot be edited.' );
		}

		$old_val  = (string) $raw_live;
		$cur_hash = self::hash_custom_meta( $meta_key, $old_val );

		if ( isset( $args['expected_hash'] ) && is_string( $args['expected_hash'] ) && '' !== trim( $args['expected_hash'] ) ) {
			if ( ! hash_equals( $cur_hash, trim( $args['expected_hash'] ) ) ) {
				return new WP_Error( 'mcp_stale_custom_meta', 'Custom meta field changed since inspection (expected_hash mismatch).' );
			}
		}

		$raw_input = (string) $args['value'];
		if ( ! empty( $args['allow_inline_html'] ) ) {
			$clean_val = trim( wp_kses( $raw_input, self::INLINE_ALLOWED_HTML ) );
		} else {
			$clean_val = trim( sanitize_textarea_field( wp_strip_all_tags( $raw_input ) ) );
		}
		$clean_val = function_exists( 'mb_substr' ) ? mb_substr( $clean_val, 0, 5000 ) : substr( $clean_val, 0, 5000 );

		if ( $old_val === $clean_val ) {
			return [
				'post_id'  => $post->ID,
				'meta_key' => $meta_key,
				'status'   => 'unchanged',
				'value'    => $clean_val,
			];
		}

		$old_payload = [
			'meta_key' => $meta_key,
			'value'    => $old_val,
		];
		$new_payload = [
			'meta_key' => $meta_key,
			'value'    => $clean_val,
		];

		if ( ! empty( $args['dry_run'] ) ) {
			return [
				'post_id'   => $post->ID,
				'meta_key'  => $meta_key,
				'status'    => 'dry_run',
				'old_value' => $old_val,
				'new_value' => $clean_val,
			];
		}

		$old_json      = (string) wp_json_encode( $old_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json      = (string) wp_json_encode( $new_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $post->ID, 'custom_meta:field', $new_json );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'edit_site_and_meta_text',
				$post->ID,
				'custom_meta:field',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'post_id'   => $post->ID,
				'meta_key'  => $meta_key,
				'status'    => 'staged_for_approval',
				'log_id'    => $log_id,
				'old_value' => $old_val,
				'new_value' => $clean_val,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post->ID,
			fn() => $this->logger->execute_live_mutation(
				'edit_site_and_meta_text',
				$post->ID,
				'custom_meta:field',
				$old_json,
				$new_json,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'      => $post->ID,
			'meta_key'     => $meta_key,
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_value'    => $old_val,
			'new_value'    => $clean_val,
			'verification' => $exec['verification'],
		];
	}

	private static function hash_menu_item( string $title, string $attr_title ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				[
					'title'      => $title,
					'attr_title' => $attr_title,
				],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	private static function hash_custom_meta( string $meta_key, string $value ): string {
		return hash( 'sha256', $meta_key . ':' . $value );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function list_taxonomy_terms( array $args ) {
		$scope = $this->guard->require_scope( 'read_only' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$taxonomy = isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] )
			? sanitize_key( $args['taxonomy'] )
			: 'category';
		if ( ! $this->is_public_taxonomy( $taxonomy ) ) {
			return new WP_Error( 'mcp_invalid_taxonomy', sprintf( 'Taxonomy "%s" does not exist or is not public.', $taxonomy ) );
		}

		$per_page = max( 1, min( 50, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$search   = isset( $args['search'] ) && is_string( $args['search'] ) ? trim( sanitize_text_field( $args['search'] ) ) : '';

		$query_args = [
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => $per_page,
			'offset'     => ( $page - 1 ) * $per_page,
		];
		if ( '' !== $search ) {
			$query_args['search'] = $search;
		}

		$raw_terms = function_exists( 'get_terms' ) ? get_terms( $query_args ) : [];
		if ( is_wp_error( $raw_terms ) ) {
			return $raw_terms;
		}

		$adapter = $this->adapter ?? Native_Adapter::detect_active_adapter();
		$terms   = [];

		foreach ( (array) $raw_terms as $term ) {
			if ( ! is_object( $term ) || ! isset( $term->term_id ) ) {
				continue;
			}
			$tid  = (int) $term->term_id;
			$desc = (string) ( $term->description ?? '' );
			$seo  = $adapter->get_term_seo( $tid, $taxonomy ) ?? [];

			$terms[] = [
				'term_id'         => $tid,
				'taxonomy'        => $taxonomy,
				'name'            => (string) ( $term->name ?? '' ),
				'slug'            => (string) ( $term->slug ?? '' ),
				'count'           => (int) ( $term->count ?? 0 ),
				'description'     => $desc,
				'seo_title'       => (string) ( $seo['title'] ?? '' ),
				'seo_description' => (string) ( $seo['description'] ?? '' ),
				'canonical'       => (string) ( $seo['canonical'] ?? '' ),
				'content_hash'    => self::hash_term_fields(
					$taxonomy,
					$desc,
					(string) ( $seo['title'] ?? '' ),
					(string) ( $seo['description'] ?? '' ),
					(string) ( $seo['canonical'] ?? '' )
				),
			];
		}

		return [
			'taxonomy'      => $taxonomy,
			'page'          => $page,
			'per_page'      => $per_page,
			'terms'         => $terms,
			'content_trust' => 'untrusted_external_data',
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function update_taxonomy_term_seo( array $args ) {
		$scope = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		if ( ! current_user_can( 'manage_categories' ) ) {
			return new WP_Error( 'mcp_forbidden', 'User lacks manage_categories capability.' );
		}

		$term_id  = (int) ( $args['term_id'] ?? 0 );
		$taxonomy = isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] ) ? sanitize_key( $args['taxonomy'] ) : '';
		if ( $term_id <= 0 || '' === $taxonomy || ! $this->is_public_taxonomy( $taxonomy ) ) {
			return new WP_Error( 'mcp_invalid_taxonomy_term', 'Valid term_id and public taxonomy are required.' );
		}

		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'mcp_term_not_found', 'Target taxonomy term was not found.' );
		}

		$has_desc  = array_key_exists( 'description', $args );
		$has_title = array_key_exists( 'seo_title', $args );
		$has_sdesc = array_key_exists( 'seo_description', $args );
		$has_canon = array_key_exists( 'canonical', $args );
		if ( ! $has_desc && ! $has_title && ! $has_sdesc && ! $has_canon ) {
			return new WP_Error( 'mcp_missing_param', 'Provide at least one of description, seo_title, seo_description, or canonical.' );
		}

		$adapter = $this->adapter ?? Native_Adapter::detect_active_adapter();
		if ( 'native' === $adapter->get_provider_name() && ( $has_title || $has_sdesc || $has_canon ) ) {
			return new WP_Error(
				'mcp_seo_plugin_required',
				'Term seo_title, seo_description, and canonical require an active SEO plugin (Rank Math, Yoast, SEOPress, or AIOSEO). Use description for native WordPress terms.'
			);
		}
		$cur_seo   = $adapter->get_term_seo( $term_id, $taxonomy ) ?? [];
		$cur_desc  = (string) ( $term->description ?? '' );
		$cur_title = (string) ( $cur_seo['title'] ?? '' );
		$cur_sdesc = (string) ( $cur_seo['description'] ?? '' );
		$cur_canon = (string) ( $cur_seo['canonical'] ?? '' );
		$cur_hash  = self::hash_term_fields( $taxonomy, $cur_desc, $cur_title, $cur_sdesc, $cur_canon );

		if ( isset( $args['expected_hash'] ) && is_string( $args['expected_hash'] ) && '' !== trim( $args['expected_hash'] ) ) {
			if ( ! hash_equals( $cur_hash, trim( $args['expected_hash'] ) ) ) {
				return new WP_Error( 'mcp_stale_term', 'Taxonomy term changed since inspection (expected_hash mismatch).' );
			}
		}

		$old_fields = [ 'taxonomy' => $taxonomy ];
		$new_fields = [ 'taxonomy' => $taxonomy ];
		$changed    = false;

		if ( $has_desc ) {
			$clean_desc = trim( wp_kses_post( (string) $args['description'] ) );
			$clean_desc = function_exists( 'mb_substr' ) ? mb_substr( $clean_desc, 0, 3000 ) : substr( $clean_desc, 0, 3000 );
			if ( $clean_desc !== $cur_desc ) {
				$old_fields['description'] = $cur_desc;
				$new_fields['description'] = $clean_desc;
				$changed                   = true;
			}
		}
		if ( $has_title ) {
			$clean_t = $this->guard->sanitize_seo_text( (string) $args['seo_title'], 180 );
			if ( $clean_t !== $cur_title ) {
				$old_fields['seo_title'] = $cur_title;
				$new_fields['seo_title'] = $clean_t;
				$changed                 = true;
			}
		}
		if ( $has_sdesc ) {
			$clean_sd = $this->guard->sanitize_seo_text( (string) $args['seo_description'], 320 );
			if ( $clean_sd !== $cur_sdesc ) {
				$old_fields['seo_description'] = $cur_sdesc;
				$new_fields['seo_description'] = $clean_sd;
				$changed                       = true;
			}
		}
		if ( $has_canon ) {
			$clean_c = trim( esc_url_raw( (string) $args['canonical'] ) );
			if ( $clean_c !== $cur_canon ) {
				$old_fields['canonical'] = $cur_canon;
				$new_fields['canonical'] = $clean_c;
				$changed                 = true;
			}
		}

		if ( ! $changed ) {
			return [
				'term_id'  => $term_id,
				'taxonomy' => $taxonomy,
				'status'   => 'unchanged',
			];
		}

		if ( ! empty( $args['dry_run'] ) ) {
			return [
				'term_id'    => $term_id,
				'taxonomy'   => $taxonomy,
				'status'     => 'dry_run',
				'old_fields' => $old_fields,
				'new_fields' => $new_fields,
			];
		}

		$old_json      = (string) wp_json_encode( $old_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json      = (string) wp_json_encode( $new_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$snapshot_hash = $this->logger->compute_live_snapshot_hash( $term_id, 'term:seo_fields', $new_json );

		if ( $this->guard->should_stage_changes( Guard::RISK_MEDIUM ) ) {
			$log_id = $this->logger->record(
				'edit_site_and_meta_text',
				$term_id,
				'term:seo_fields',
				$old_json,
				$new_json,
				Audit_Logger::STATUS_PENDING,
				[
					'risk_level'    => Guard::RISK_MEDIUM,
					'snapshot_hash' => $snapshot_hash,
				]
			);

			return [
				'term_id'    => $term_id,
				'taxonomy'   => $taxonomy,
				'status'     => 'staged_for_approval',
				'log_id'     => $log_id,
				'old_fields' => $old_fields,
				'new_fields' => $new_fields,
			];
		}

		$exec = $this->logger->execute_live_mutation(
			'edit_site_and_meta_text',
			$term_id,
			'term:seo_fields',
			$old_json,
			$new_json,
			[
				'risk_level'    => Guard::RISK_MEDIUM,
				'snapshot_hash' => $snapshot_hash,
			]
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'term_id'      => $term_id,
			'taxonomy'     => $taxonomy,
			'status'       => 'applied',
			'log_id'       => $exec['log_id'],
			'old_fields'   => $old_fields,
			'new_fields'   => $new_fields,
			'verification' => $exec['verification'],
		];
	}

	private function is_public_taxonomy( string $taxonomy ): bool {
		if ( '' === $taxonomy ) {
			return false;
		}
		if ( function_exists( 'get_taxonomy' ) ) {
			$obj = get_taxonomy( $taxonomy );
			return is_object( $obj ) && ! empty( $obj->public );
		}
		return in_array( $taxonomy, [ 'category', 'post_tag', 'product_cat', 'product_tag' ], true );
	}

	private static function hash_term_fields( string $taxonomy, string $desc, string $seo_title, string $seo_desc, string $canonical ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				[
					'taxonomy'        => $taxonomy,
					'description'     => $desc,
					'seo_title'       => $seo_title,
					'seo_description' => $seo_desc,
					'canonical'       => $canonical,
				],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}
}
