<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
use WP_Post;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Optimization_Bundle_Compiler {

	public const MAX_OPERATIONS   = 25;
	public const MAX_UNIQUE_POSTS = 20;

	private const ALLOWED_OP_TYPES = [
		'seo_meta',
		'post_core',
		'media_meta',
		'elementor_widget',
		'gutenberg_block',
		'classic_html_node',
		'schema_patch',
		'internal_link',
		'redirect',
	];

	private const ALLOWED_SCHEMA_PATCH_FIELDS = [
		'headline',
		'name',
		'description',
		'alternateName',
	];

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Audit_Logger $logger;
	private ?Preflight_Analyzer $preflight;
	private ?Client_Approval_Portal $approval_portal;
	private ?Internal_Link_Engine $link_engine;
	private ?Redirect_Adapter_Interface $redirect_adapter;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		Audit_Logger $logger,
		?Preflight_Analyzer $preflight = null,
		?Client_Approval_Portal $approval_portal = null,
		?Internal_Link_Engine $link_engine = null,
		?Redirect_Adapter_Interface $redirect_adapter = null
	) {
		$this->guard            = $guard;
		$this->adapter          = $adapter;
		$this->logger           = $logger;
		$this->preflight        = $preflight;
		$this->approval_portal  = $approval_portal;
		$this->link_engine      = $link_engine;
		$this->redirect_adapter = $redirect_adapter;
	}

	/**
	 * Run deterministic Pre-Commit SEO Linter across all bundle operations without writing.
	 *
	 * @param array<int, mixed> $operations
	 * @return array<string, mixed>|WP_Error
	 */
	public function lint_bundle( array $operations ) {
		if ( empty( $operations ) ) {
			return new WP_Error( 'mcp_empty_bundle', 'operations array (1..25 items) is required.' );
		}

		$policy_eval = $this->guard->evaluate_policy( 'bulk_batch', 0, [ 'batch_size' => count( $operations ) ] );
		if ( ! $policy_eval['allowed'] ) {
			return new WP_Error(
				$policy_eval['rule_code'],
				$policy_eval['reason'],
				[ 'status' => 403 ]
			);
		}

		if ( count( $operations ) > self::MAX_OPERATIONS ) {
			return new WP_Error( 'mcp_bundle_too_large', sprintf( 'Maximum %d operations allowed per bundle.', self::MAX_OPERATIONS ) );
		}

		$unique_posts = [];
		$errors       = [];
		$warnings     = [];
		$staged_items = [];
		$skipped      = [];
		$serp_previews = [];

		// Track titles & focus keywords per post inside this bundle for duplicate detection.
		$bundle_titles = [];
		$bundle_focus  = [];

		foreach ( $operations as $idx => $raw_op ) {
			if ( ! is_array( $raw_op ) ) {
				$errors[] = [
					'index'   => $idx,
					'code'    => 'invalid_operation',
					'message' => 'Operation must be an object.',
				];
				continue;
			}

			$op_type = sanitize_key( (string) ( $raw_op['op_type'] ?? '' ) );
			$post_id = (int) ( $raw_op['post_id'] ?? 0 );

			if ( ! in_array( $op_type, self::ALLOWED_OP_TYPES, true ) ) {
				$errors[] = [
					'index'   => $idx,
					'post_id' => $post_id,
					'code'    => 'invalid_op_type',
					'message' => sprintf( 'Unsupported op_type "%s".', $op_type ),
				];
				continue;
			}

			if ( 'redirect' === $op_type && $post_id <= 0 ) {
				$post = new WP_Post( [ 'ID' => 0, 'post_type' => 'redirect', 'post_status' => 'publish' ] );
			} else {
				$post = $this->guard->validate_post_access( $post_id, true );
				if ( is_wp_error( $post ) ) {
					$errors[] = [
						'index'   => $idx,
						'post_id' => $post_id,
						'op_type' => $op_type,
						'code'    => $post->get_error_code(),
						'message' => $post->get_error_message(),
					];
					continue;
				}

				$unique_posts[ $post->ID ] = true;
				if ( count( $unique_posts ) > self::MAX_UNIQUE_POSTS ) {
					return new WP_Error( 'mcp_bundle_too_many_posts', sprintf( 'Maximum %d unique posts allowed per bundle.', self::MAX_UNIQUE_POSTS ) );
				}
			}

			$compiled = $this->compile_single_operation(
				$idx,
				$op_type,
				$post,
				$raw_op,
				$errors,
				$warnings,
				$skipped,
				$serp_previews,
				$bundle_titles,
				$bundle_focus
			);

			foreach ( $compiled as $item ) {
				$staged_items[] = $item;
			}
		}

		return [
			'valid'         => empty( $errors ),
			'ready_count'   => count( $staged_items ),
			'blocked_count' => count( $errors ),
			'skipped_count' => count( $skipped ),
			'lint_report'   => [
				'errors'   => $errors,
				'warnings' => $warnings,
			],
			'serp_previews'     => $serp_previews,
			'skipped_unchanged' => $skipped,
			'_compiled_items'   => $staged_items,
		];
	}

	/**
	 * Lint and stage all valid operations under one unified batch_id (always pending approval).
	 *
	 * @param array<int, mixed>    $operations
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>|WP_Error
	 */
	public function stage_bundle( array $operations, array $options = [] ) {
		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error(
				'mcp_read_only_mode',
				'Server is in read_only mode. Staging optimization bundles is blocked.'
			);
		}

		if ( ! empty( $options['create_approval_link'] ) ) {
			$admin_scope = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $admin_scope ) ) {
				return $admin_scope;
			}
		}

		// Enforce scope for every op_type present in the bundle before staging.
		foreach ( $operations as $raw_op ) {
			if ( ! is_array( $raw_op ) ) {
				continue;
			}
			$op_type   = sanitize_key( (string) ( $raw_op['op_type'] ?? '' ) );
			$req_scope = 'redirect' === $op_type
				? 'technical_admin'
				: ( in_array( $op_type, [ 'seo_meta', 'media_meta', 'schema_patch' ], true ) ? 'meta_write' : 'content_write' );
			$scope_err = $this->guard->require_scope( $req_scope );
			if ( is_wp_error( $scope_err ) ) {
				return $scope_err;
			}
		}

		$linted = $this->lint_bundle( $operations );
		if ( is_wp_error( $linted ) ) {
			return $linted;
		}

		if ( empty( $linted['valid'] ) ) {
			return new WP_Error(
				'mcp_bundle_lint_failed',
				'Bundle failed Pre-Commit SEO Linter; no changes were staged.',
				[ 'lint_report' => $linted['lint_report'] ]
			);
		}

		$compiled_items = (array) ( $linted['_compiled_items'] ?? [] );
		if ( empty( $compiled_items ) ) {
			return [
				'status'            => 'unchanged',
				'ready_count'       => 0,
				'skipped_count'     => $linted['skipped_count'],
				'skipped_unchanged' => $linted['skipped_unchanged'],
				'lint_report'       => $linted['lint_report'],
			];
		}

		$label_raw = isset( $options['bundle_label'] ) && is_string( $options['bundle_label'] )
			? sanitize_key( $options['bundle_label'] )
			: '';
		$batch_id  = '' !== $label_raw
			? substr( $label_raw . '_' . bin2hex( random_bytes( 4 ) ), 0, 64 )
			: 'bundle_' . bin2hex( random_bytes( 5 ) );

		$log_ids = [];
		foreach ( $compiled_items as $item ) {
			$pid           = (int) $item['post_id'];
			$field_key     = (string) $item['field_key'];
			$old_val       = (string) $item['old_value'];
			$new_val       = (string) $item['new_value'];
			$risk          = (string) ( $item['risk_level'] ?? Guard::RISK_MEDIUM );
			$snapshot_hash = $this->logger->compute_live_snapshot_hash( $pid, $field_key, $new_val );

			$log_id = $this->logger->record(
				'compile_optimization_bundle',
				$pid,
				$field_key,
				$old_val,
				$new_val,
				Audit_Logger::STATUS_PENDING,
				[
					'batch_id'      => $batch_id,
					'risk_level'    => $risk,
					'snapshot_hash' => $snapshot_hash,
				]
			);
			$log_ids[] = $log_id;
		}

		$result = [
			'status'            => 'staged_for_approval',
			'batch_id'          => $batch_id,
			'staged_count'      => count( $log_ids ),
			'log_ids'           => $log_ids,
			'skipped_count'     => $linted['skipped_count'],
			'skipped_unchanged' => $linted['skipped_unchanged'],
			'lint_report'       => $linted['lint_report'],
			'serp_previews'     => $linted['serp_previews'],
		];

		if ( ! empty( $options['create_approval_link'] ) && null !== $this->approval_portal ) {
			$ttl_hours    = isset( $options['ttl_hours'] ) ? (int) $options['ttl_hours'] : Client_Approval_Portal::DEFAULT_TTL_HOURS;
			$client_label = isset( $options['client_label'] ) && is_string( $options['client_label'] ) ? $options['client_label'] : '';
			$portal_res   = $this->approval_portal->create_approval_link( $batch_id, $ttl_hours, $client_label );
			if ( ! is_wp_error( $portal_res ) ) {
				$result['approval_portal'] = Client_Approval_Portal::redact_for_mcp( $portal_res );
			} else {
				$result['approval_portal_error'] = $portal_res->get_error_message();
			}
		}

		do_action( 'wp_seo_mcp_bundle_staged', $batch_id, $result );
		return $result;
	}

	/**
	 * @param array<string, mixed>             $raw_op
	 * @param array<int, array<string, mixed>> $errors
	 * @param array<int, array<string, mixed>> $warnings
	 * @param array<int, array<string, mixed>> $skipped
	 * @param array<int, array<string, mixed>> $serp_previews
	 * @param array<string, int>               $bundle_titles
	 * @param array<string, int>               $bundle_focus
	 * @return array<int, array<string, mixed>>
	 */
	private function compile_single_operation(
		int $idx,
		string $op_type,
		WP_Post $post,
		array $raw_op,
		array &$errors,
		array &$warnings,
		array &$skipped,
		array &$serp_previews,
		array &$bundle_titles,
		array &$bundle_focus
	): array {
		$post_id = $post->ID;

		if ( 'seo_meta' === $op_type ) {
			$out       = [];
			$title_val = '';
			$focus_val = '';

			foreach ( [ 'title', 'description', 'focus_keyword', 'canonical' ] as $fk ) {
				if ( ! array_key_exists( $fk, $raw_op ) || ! is_string( $raw_op[ $fk ] ) ) {
					continue;
				}
				if ( 'canonical' === $fk ) {
					$clean = trim( esc_url_raw( $raw_op[ $fk ] ) );
				} else {
					$max   = 'description' === $fk ? 320 : 180;
					$clean = $this->guard->sanitize_seo_text( $raw_op[ $fk ], $max );
				}
				$old = $this->adapter->get_field( $post_id, $fk );
				if ( $clean === $old ) {
					$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'field' => 'seo:' . $fk ];
					continue;
				}

				if ( 'title' === $fk ) {
					$title_val = $clean;
					$px        = Path_Normalizer::estimate_serp_pixel_width( $clean, 18 );
					$serp_previews[] = [
						'post_id'    => $post_id,
						'field'      => 'title',
						'pixel_width'=> $px,
						'truncated'  => $px > 580,
					];
					if ( $px > 580 ) {
						$warnings[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'title_pixel_overflow', 'pixel_width' => $px ];
					} elseif ( $px > 0 && $px < 180 ) {
						$warnings[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'title_too_short', 'pixel_width' => $px ];
					}

					$norm_t = trim( Path_Normalizer::normalize_persian_and_latin( $clean ) );
					if ( '' !== $norm_t ) {
						if ( isset( $bundle_titles[ $norm_t ] ) && $bundle_titles[ $norm_t ] !== $post_id ) {
							$errors[] = [
								'index'              => $idx,
								'post_id'            => $post_id,
								'code'               => 'duplicate_in_bundle',
								'field'              => 'seo:title',
								'conflicting_post_id'=> $bundle_titles[ $norm_t ],
								'message'            => 'Duplicate SEO title inside bundle.',
							];
							return [];
						}
						$bundle_titles[ $norm_t ] = $post_id;
					}
				}

				if ( 'description' === $fk ) {
					$px = Path_Normalizer::estimate_serp_pixel_width( $clean, 13 );
					$serp_previews[] = [
						'post_id'    => $post_id,
						'field'      => 'description',
						'pixel_width'=> $px,
						'truncated'  => $px > 920,
					];
					if ( $px > 920 ) {
						$warnings[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'description_pixel_overflow', 'pixel_width' => $px ];
					} elseif ( $px > 0 && $px < 350 ) {
						$warnings[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'description_too_short', 'pixel_width' => $px ];
					}
				}

				if ( 'focus_keyword' === $fk ) {
					$focus_val = $clean;
					$norm_f    = trim( Path_Normalizer::normalize_persian_and_latin( $clean ) );
					if ( '' !== $norm_f ) {
						if ( isset( $bundle_focus[ $norm_f ] ) && $bundle_focus[ $norm_f ] !== $post_id ) {
							$errors[] = [
								'index'              => $idx,
								'post_id'            => $post_id,
								'code'               => 'duplicate_in_bundle',
								'field'              => 'seo:focus_keyword',
								'conflicting_post_id'=> $bundle_focus[ $norm_f ],
								'message'            => 'Duplicate focus_keyword inside bundle.',
							];
							return [];
						}
						$bundle_focus[ $norm_f ] = $post_id;
					}
				}

				$out[] = [
					'post_id'    => $post_id,
					'field_key'  => 'seo:' . $fk,
					'old_value'  => $old,
					'new_value'  => $clean,
					'risk_level' => Guard::RISK_LOW,
				];
			}

			if ( null !== $this->preflight && ( '' !== $title_val || '' !== $focus_val ) ) {
				$pf = $this->preflight->check_cannibalization_before_publish(
					'' !== $title_val ? $title_val : (string) $post->post_title,
					$focus_val,
					[],
					$post_id,
					3
				);
				if ( 'safe_to_publish' !== ( $pf['verdict'] ?? 'safe_to_publish' ) ) {
					$warnings[] = [
						'index'           => $idx,
						'post_id'         => $post_id,
						'code'            => 'site_cannibalization_warning',
						'verdict'         => $pf['verdict'],
						'competing_posts' => $pf['competing_posts'] ?? [],
					];
				}
			}

			return $out;
		}

		if ( 'post_core' === $op_type ) {
			$old_fields = [];
			$new_fields = [];
			if ( array_key_exists( 'post_title', $raw_op ) ) {
				$clean_t = trim( sanitize_text_field( wp_strip_all_tags( (string) $raw_op['post_title'] ) ) );
				if ( '' === $clean_t ) {
					$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'mcp_empty_post_title', 'message' => 'post_title cannot be empty.' ];
					return [];
				}
				$clean_t = function_exists( 'mb_substr' ) ? mb_substr( $clean_t, 0, 300 ) : substr( $clean_t, 0, 300 );
				if ( $clean_t !== (string) $post->post_title ) {
					$old_fields['post_title'] = (string) $post->post_title;
					$new_fields['post_title'] = $clean_t;
				}
			}
			if ( array_key_exists( 'post_excerpt', $raw_op ) ) {
				$clean_e = trim( sanitize_textarea_field( wp_strip_all_tags( (string) $raw_op['post_excerpt'] ) ) );
				$clean_e = function_exists( 'mb_substr' ) ? mb_substr( $clean_e, 0, 2000 ) : substr( $clean_e, 0, 2000 );
				if ( $clean_e !== (string) $post->post_excerpt ) {
					$old_fields['post_excerpt'] = (string) $post->post_excerpt;
					$new_fields['post_excerpt'] = $clean_e;
				}
			}
			if ( empty( $new_fields ) ) {
				$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'post_core' ];
				return [];
			}
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'post_core:fields',
					'old_value'  => (string) wp_json_encode( $old_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new_value'  => (string) wp_json_encode( $new_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => Guard::RISK_MEDIUM,
				],
			];
		}

		if ( 'media_meta' === $op_type ) {
			if ( 'attachment' !== $post->post_type || ! wp_attachment_is_image( $post_id ) ) {
				$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'mcp_not_an_image', 'message' => 'media_meta requires an image attachment post_id.' ];
				return [];
			}
			$has_alt   = array_key_exists( 'alt_text', $raw_op );
			$has_title = array_key_exists( 'title', $raw_op );
			$has_cap   = array_key_exists( 'caption', $raw_op );
			$has_desc  = array_key_exists( 'description', $raw_op );

			if ( $has_alt && ! $has_title && ! $has_cap && ! $has_desc ) {
				$new_alt = $this->guard->sanitize_seo_text( (string) $raw_op['alt_text'], 180 );
				$old_alt = (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
				if ( $new_alt === $old_alt ) {
					$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'media_meta' ];
					return [];
				}
				return [
					[
						'post_id'    => $post_id,
						'field_key'  => 'media:alt',
						'old_value'  => $old_alt,
						'new_value'  => $new_alt,
						'risk_level' => Guard::RISK_LOW,
					],
				];
			}

			$old_f = [];
			$new_f = [];
			if ( $has_alt ) {
				$v = $this->guard->sanitize_seo_text( (string) $raw_op['alt_text'], 180 );
				$o = (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true );
				if ( $v !== $o ) {
					$old_f['alt_text'] = $o;
					$new_f['alt_text'] = $v;
				}
			}
			if ( $has_title ) {
				$v = trim( sanitize_text_field( wp_strip_all_tags( (string) $raw_op['title'] ) ) );
				if ( '' === $v ) {
					$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'mcp_empty_title', 'message' => 'Attachment title cannot be empty.' ];
					return [];
				}
				if ( $v !== (string) $post->post_title ) {
					$old_f['title'] = (string) $post->post_title;
					$new_f['title'] = $v;
				}
			}
			if ( $has_cap ) {
				$v = trim( sanitize_textarea_field( wp_strip_all_tags( (string) $raw_op['caption'] ) ) );
				if ( $v !== (string) $post->post_excerpt ) {
					$old_f['caption'] = (string) $post->post_excerpt;
					$new_f['caption'] = $v;
				}
			}
			if ( $has_desc ) {
				$v = trim( sanitize_textarea_field( wp_strip_all_tags( (string) $raw_op['description'] ) ) );
				if ( $v !== (string) $post->post_content ) {
					$old_f['description'] = (string) $post->post_content;
					$new_f['description'] = $v;
				}
			}
			if ( empty( $new_f ) ) {
				$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'media_meta' ];
				return [];
			}
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'media:fields',
					'old_value'  => (string) wp_json_encode( $old_f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new_value'  => (string) wp_json_encode( $new_f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => Guard::RISK_LOW,
				],
			];
		}

		if ( 'elementor_widget' === $op_type ) {
			$widget_id = isset( $raw_op['widget_id'] ) ? sanitize_key( (string) $raw_op['widget_id'] ) : '';
			$field     = isset( $raw_op['field'] ) ? trim( (string) $raw_op['field'] ) : '';
			$before    = '' !== $widget_id ? Elementor_DOM_Helper::read_widget_state( $post_id, $widget_id, $field ) : null;

			if ( null === $before || ! empty( $before['is_dynamic_text'] ) || ! empty( $before['is_caption_locked'] ) ) {
				$errors[] = [
					'index'   => $idx,
					'post_id' => $post_id,
					'code'    => 'missing_or_locked_widget',
					'message' => null === $before
						? 'Elementor widget or field not found.'
						: ( ! empty( $before['is_caption_locked'] ) ? 'image_caption_uses_attachment' : 'dynamic_tag_locked' ),
				];
				return [];
			}

			$w_type         = (string) ( $before['widget_type'] ?? '' );
			$resolved_field = (string) ( $before['field'] ?? $field );
			$old_p          = [ 'widget_id' => $widget_id, 'field' => $resolved_field ];
			$new_p          = [ 'widget_id' => $widget_id, 'field' => $resolved_field ];
			$dirty          = false;

			if ( array_key_exists( 'text', $raw_op ) && is_string( $raw_op['text'] ) ) {
				$san_mode = Elementor_DOM_Helper::get_field_sanitizer( $w_type, $resolved_field );
				$clean_tx = 'kses_post' === $san_mode
					? wp_kses_post( $raw_op['text'] )
					: ( 'textarea' === $san_mode ? sanitize_textarea_field( $raw_op['text'] ) : sanitize_text_field( $raw_op['text'] ) );
				if ( $clean_tx !== (string) ( $before['text'] ?? '' ) ) {
					$old_p['text'] = (string) ( $before['text'] ?? '' );
					$new_p['text'] = $clean_tx;
					$dirty         = true;
				}
			}
			if ( array_key_exists( 'tag', $raw_op ) && is_string( $raw_op['tag'] ) ) {
				$clean_tag = strtolower( trim( $raw_op['tag'] ) );
				if ( $clean_tag !== (string) ( $before['tag'] ?? '' ) ) {
					$old_p['tag'] = (string) ( $before['tag'] ?? '' );
					$new_p['tag'] = $clean_tag;
					$dirty        = true;
				}
			}
			if ( ! $dirty ) {
				$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'elementor_widget', 'widget_id' => $widget_id ];
				return [];
			}
			$risk = in_array( (string) $post->post_type, [ 'elementor_library', 'cms_block' ], true )
				? Guard::RISK_HIGH
				: Guard::RISK_MEDIUM;
			if ( Guard::RISK_HIGH === $risk ) {
				$blast = Elementor_V2_Service::audit_templates_blast_radius( [ 'post', 'page', 'product' ], $post_id, 30 );
				$warnings[] = [
					'index'          => $idx,
					'post_id'        => $post_id,
					'code'           => 'global_template_blast_radius',
					'affected_count' => (int) ( $blast['templates'][0]['used_in_count'] ?? 0 ),
				];
			}
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'elementor:widget',
					'old_value'  => (string) wp_json_encode( $old_p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new_value'  => (string) wp_json_encode( $new_p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => $risk,
				],
			];
		}

		if ( 'internal_link' === $op_type ) {
			if ( null === $this->link_engine ) {
				$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'mcp_link_engine_unavailable', 'message' => 'Internal_Link_Engine is not initialized.' ];
				return [];
			}
			$target_url    = isset( $raw_op['target_url'] ) ? trim( (string) $raw_op['target_url'] ) : '';
			$anchor_text   = isset( $raw_op['anchor_text'] ) ? trim( (string) $raw_op['anchor_text'] ) : '';
			$location_type = isset( $raw_op['location_type'] ) ? sanitize_key( (string) $raw_op['location_type'] ) : 'auto';
			$location_id   = isset( $raw_op['location_id'] ) ? sanitize_text_field( (string) $raw_op['location_id'] ) : '';

			$preview = $this->link_engine->preview_insertion( $post_id, $target_url, $anchor_text, $location_type, $location_id );
			if ( is_wp_error( $preview ) ) {
				$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => $preview->get_error_code(), 'message' => $preview->get_error_message() ];
				return [];
			}
			$loc_type = (string) ( $preview['location_type'] ?? $location_type );
			$loc_id   = (string) ( $preview['location_id'] ?? $location_id );
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'link:insert',
					'old_value'  => (string) wp_json_encode( [
						'location_type' => $loc_type,
						'location_id'   => $loc_id,
						'target_url'    => $target_url,
						'anchor_text'   => $anchor_text,
						'old_html'      => (string) ( $preview['old_html'] ?? '' ),
					], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new_value'  => (string) wp_json_encode( [
						'location_type' => $loc_type,
						'location_id'   => $loc_id,
						'target_url'    => $target_url,
						'anchor_text'   => $anchor_text,
						'new_html'      => (string) ( $preview['new_html'] ?? '' ),
					], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => Guard::RISK_MEDIUM,
				],
			];
		}

		if ( 'redirect' === $op_type ) {
			$source_uri  = isset( $raw_op['source_url'] ) ? Path_Normalizer::normalize_path( (string) $raw_op['source_url'] ) : '';
			$target_url  = isset( $raw_op['target_url'] ) ? trim( esc_url_raw( (string) $raw_op['target_url'] ) ) : '';
			$header_code = isset( $raw_op['header_code'] ) ? (int) $raw_op['header_code'] : 301;
			if ( '' === $source_uri || '/' === $source_uri || ( '' === $target_url && 410 !== $header_code ) ) {
				$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'invalid_redirect_op', 'message' => 'redirect requires non-root source_url and valid target_url.' ];
				return [];
			}
			if ( null !== $this->redirect_adapter && $this->redirect_adapter->redirect_exists( $source_uri ) ) {
				$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'redirect', 'source_url' => $source_uri ];
				return [];
			}
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'redirect:create',
					'old_value'  => '',
					'new_value'  => (string) wp_json_encode( [
						'source_uri'  => $source_uri,
						'target_url'  => $target_url,
						'header_code' => in_array( $header_code, [ 301, 302, 307, 410 ], true ) ? $header_code : 301,
					], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => Guard::RISK_HIGH,
				],
			];
		}

		if ( 'gutenberg_block' === $op_type ) {
			$block_path = isset( $raw_op['block_path'] ) ? trim( (string) $raw_op['block_path'] ) : '';
			$before     = '' !== $block_path ? Gutenberg_Service::read_block_state( $post_id, $block_path ) : null;
			if ( null === $before || empty( $before['editable'] ) ) {
				$errors[] = [
					'index'   => $idx,
					'post_id' => $post_id,
					'code'    => 'missing_or_locked_block',
					'message' => (string) ( $before['lock_reason'] ?? 'Gutenberg block not found or locked.' ),
				];
				return [];
			}

			$b_name = (string) ( $before['block_name'] ?? '' );
			$old_p  = [ 'block_path' => $block_path, 'block_name' => $b_name ];
			$new_p  = [ 'block_path' => $block_path, 'block_name' => $b_name ];
			$dirty  = false;

			foreach ( [ 'text', 'caption', 'citation', 'summary', 'alt' ] as $prop ) {
				if ( array_key_exists( $prop, $raw_op ) && is_string( $raw_op[ $prop ] ) ) {
					$val = 'summary' === $prop || 'alt' === $prop
						? trim( sanitize_text_field( wp_strip_all_tags( $raw_op[ $prop ] ) ) )
						: ( in_array( $prop, [ 'caption', 'citation' ], true ) || 'core/list-item' === $b_name
							? Gutenberg_Service::sanitize_inline_html( $raw_op[ $prop ] )
							: trim( wp_kses_post( $raw_op[ $prop ] ) ) );
					if ( $val !== (string) ( $before[ $prop ] ?? '' ) ) {
						$old_p[ $prop ] = (string) ( $before[ $prop ] ?? '' );
						$new_p[ $prop ] = $val;
						$dirty          = true;
					}
				}
			}

			if ( ! $dirty ) {
				$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'gutenberg_block', 'block_path' => $block_path ];
				return [];
			}
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'gutenberg:block',
					'old_value'  => (string) wp_json_encode( $old_p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new_value'  => (string) wp_json_encode( $new_p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => Guard::RISK_MEDIUM,
				],
			];
		}

		if ( 'classic_html_node' === $op_type ) {
			$node_path = isset( $raw_op['node_path'] ) ? trim( (string) $raw_op['node_path'] ) : '';
			$update    = [ 'node_path' => $node_path ];
			foreach ( [ 'text', 'href', 'is_external', 'nofollow' ] as $k ) {
				if ( array_key_exists( $k, $raw_op ) ) {
					$update[ $k ] = $raw_op[ $k ];
				}
			}
			$preview = Classic_HTML_Service::preview_updates( $post_id, [ $update ] );
			if ( is_wp_error( $preview ) ) {
				$errors[] = [
					'index'   => $idx,
					'post_id' => $post_id,
					'code'    => $preview->get_error_code(),
					'message' => $preview->get_error_message(),
				];
				return [];
			}
			$change = $preview['changes'][0] ?? null;
			if ( ! is_array( $change ) ) {
				$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'classic_html_node', 'node_path' => $node_path ];
				return [];
			}
			return [
				[
					'post_id'    => $post_id,
					'field_key'  => 'classic_html:node',
					'old_value'  => (string) wp_json_encode( $change['old_value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'new_value'  => (string) wp_json_encode( $change['new_value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'risk_level' => Guard::RISK_MEDIUM,
				],
			];
		}

		// schema_patch
		$patch_key   = isset( $raw_op['patch_key'] ) ? sanitize_key( (string) $raw_op['patch_key'] ) : '';
		$target_type = isset( $raw_op['target_type'] ) ? trim( sanitize_text_field( (string) $raw_op['target_type'] ) ) : '';
		$target_id   = isset( $raw_op['target_id_contains'] ) ? trim( sanitize_text_field( (string) $raw_op['target_id_contains'] ) ) : '';
		$raw_fields  = isset( $raw_op['text_fields'] ) && is_array( $raw_op['text_fields'] ) ? $raw_op['text_fields'] : [];

		if ( '' === $patch_key || ( '' === $target_type && '' === $target_id ) || empty( $raw_fields ) ) {
			$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'invalid_schema_patch', 'message' => 'schema_patch requires patch_key, target_type/target_id_contains, and text_fields.' ];
			return [];
		}

		$clean_fields = [];
		foreach ( $raw_fields as $fk => $fv ) {
			if ( ! in_array( (string) $fk, self::ALLOWED_SCHEMA_PATCH_FIELDS, true ) || ! is_string( $fv ) ) {
				continue;
			}
			$san = trim( sanitize_text_field( wp_strip_all_tags( $fv ) ) );
			if ( '' !== $san ) {
				$clean_fields[ (string) $fk ] = $san;
			}
		}
		if ( empty( $clean_fields ) ) {
			$errors[] = [ 'index' => $idx, 'post_id' => $post_id, 'code' => 'empty_schema_patch_fields', 'message' => 'No valid text_fields provided for schema_patch.' ];
			return [];
		}

		$old_overrides = Schema_Runtime::get_overrides( $post_id );
		$new_overrides = $old_overrides;
		$entry         = [ 'text_fields' => $clean_fields ];
		if ( '' !== $target_type ) {
			$entry['target_type'] = $target_type;
		}
		if ( '' !== $target_id ) {
			$entry['target_id_contains'] = $target_id;
		}
		$new_overrides['text_patches'][ $patch_key ] = $entry;

		$old_json = (string) wp_json_encode( $old_overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( $old_json === $new_json ) {
			$skipped[] = [ 'index' => $idx, 'post_id' => $post_id, 'op_type' => 'schema_patch', 'patch_key' => $patch_key ];
			return [];
		}

		return [
			[
				'post_id'    => $post_id,
				'field_key'  => 'schema:override',
				'old_value'  => $old_json,
				'new_value'  => $new_json,
				'risk_level' => Guard::RISK_MEDIUM,
			],
		];
	}
}
