<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Atomic_Lock;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Schema_Graph {

	private const ALLOWED_TYPES = [
		'FAQPage',
		'Person',
		'Course',
		'LocalBusiness',
		'EducationalOrganization',
		'Article',
		'BlogPosting',
		'HowTo',
		'Service',
		'Organization',
	];

	private const ALLOWED_PATCH_TEXT_FIELDS = [
		'headline',
		'name',
		'description',
		'alternateName',
	];

	private const PROTECTED_DISABLE_TYPES = [
		'WebSite',
		'Organization',
		'EducationalOrganization',
	];

	private Guard $guard;
	private Audit_Logger $logger;
	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, Audit_Logger $logger, ?SEO_Adapter_Interface $adapter = null ) {
		$this->guard   = $guard;
		$this->logger  = $logger;
		$this->adapter = $adapter ?? Native_Adapter::detect_active_adapter();
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_schema_graph',
			'Inspect or safely manage per-post JSON-LD schema overrides (_wp_seo_mcp_schema_overrides) applied via the active SEO plugin JSON-LD filter or native JSON-LD output. Supports FAQPage, Person, Course, LocalBusiness, EducationalOrganization, Article, BlogPosting, HowTo, Service, Organization, and patch_entity_text.',
			[
				'type'       => 'object',
				'required'   => [ 'action', 'post_id' ],
				'properties' => [
					'action'            => [
						'type'        => 'string',
						'enum'        => [ 'inspect_overrides', 'upsert_entity', 'disable_entity', 'clear_overrides', 'patch_entity_text' ],
						'description' => 'Operation to perform.',
					],
					'post_id'           => [
						'type'        => 'integer',
						'description' => 'Target WordPress post or page ID.',
					],
					'entity_key'        => [
						'type'        => 'string',
						'description' => 'Unique key for the schema entity (for upsert_entity, e.g. faq_main, person_main).',
					],
					'patch_key'         => [
						'type'        => 'string',
						'description' => 'Unique key for text patch (for patch_entity_text, e.g. article_headline).',
					],
					'schema_type'       => [
						'type'        => 'string',
						'enum'        => self::ALLOWED_TYPES,
						'description' => 'Schema.org @type (for upsert_entity).',
					],
					'fields'            => [
						'type'                 => 'object',
						'description'          => 'Structured fields by schema_type.',
						'additionalProperties' => true,
						'properties'           => [
							'questions'     => [
								'type'        => 'array',
								'description' => 'FAQPage items: array of {question, answer}.',
							],
							'steps'         => [
								'type'        => 'array',
								'description' => 'HowTo steps: array of {name, text}.',
							],
							'headline'      => [
								'type'        => 'string',
								'description' => 'Article / BlogPosting headline.',
							],
							'name'          => [
								'type'        => 'string',
								'description' => 'Entity name (Person, Course, LocalBusiness, EducationalOrganization, HowTo, Service, Organization).',
							],
							'author_name'   => [
								'type'        => 'string',
								'description' => 'Article / BlogPosting author name.',
							],
							'keywords'      => [
								'type'        => 'array',
								'description' => 'Article / BlogPosting keywords array.',
							],
							'serviceType'   => [
								'type'        => 'string',
								'description' => 'Service type.',
							],
							'areaServed'    => [
								'type'        => 'string',
								'description' => 'Service areaServed.',
							],
							'logo'          => [
								'type'        => 'string',
								'description' => 'Organization logo URL.',
							],
							'jobTitle'      => [
								'type'        => 'string',
								'description' => 'Person jobTitle.',
							],
							'sameAs'        => [
								'type'        => 'array',
								'description' => 'Social/profile URLs for Person or Organization.',
							],
							'description'   => [
								'type'        => 'string',
								'description' => 'Entity description.',
							],
							'provider_name' => [
								'type'        => 'string',
								'description' => 'Course or Service provider organization name.',
							],
							'provider_url'  => [
								'type'        => 'string',
								'description' => 'Course or Service provider organization URL.',
							],
							'inLanguage'    => [
								'type'        => 'string',
								'description' => 'ISO language code (defaults to active WordPress site locale).',
							],
							'telephone'     => [
								'type'        => 'string',
								'description' => 'LocalBusiness / EducationalOrganization / Organization telephone.',
							],
							'address'       => [
								'type'        => 'string',
								'description' => 'LocalBusiness / EducationalOrganization address.',
							],
						],
					],
					'text_fields'       => [
						'type'        => 'object',
						'description' => 'For patch_entity_text: map of allowed text fields (headline, name, description, alternateName) to override on matching existing JSON-LD nodes.',
						'properties'  => [
							'headline'      => [ 'type' => 'string' ],
							'name'          => [ 'type' => 'string' ],
							'description'   => [ 'type' => 'string' ],
							'alternateName' => [ 'type' => 'string' ],
						],
					],
					'target_type'       => [
						'type'        => 'string',
						'description' => 'Schema @type to disable or patch on this post (e.g. Article).',
					],
					'target_id_contains' => [
						'type'        => 'string',
						'description' => 'Substring of @id to disable or patch on this post (e.g. #author).',
					],
					'allow_duplicate'    => [
						'type'        => 'boolean',
						'description' => 'Allow adding an entity even if the active SEO plugin already outputs that @type.',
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
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action  = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';
		$post_id = (int) ( $args['post_id'] ?? 0 );

		switch ( $action ) {
			case 'inspect_overrides':
				return $this->inspect_overrides( $post_id );

			case 'upsert_entity':
				return $this->upsert_entity( $post_id, $args );

			case 'disable_entity':
				return $this->disable_entity( $post_id, $args );

			case 'clear_overrides':
				return $this->clear_overrides( $post_id );

			case 'patch_entity_text':
				return $this->patch_entity_text( $post_id, $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use inspect_overrides, upsert_entity, disable_entity, clear_overrides, or patch_entity_text.' );
		}
	}

	/**
	 * @return array|WP_Error
	 */
	private function inspect_overrides( int $post_id ) {
		$post = $this->guard->validate_post_access( $post_id, false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$keys      = $this->adapter->get_post_schema_keys( $post->ID );
		$overrides = Schema_Runtime::get_overrides( $post->ID );
		$policies  = [];
		if ( class_exists( Tool_Schema::class ) ) {
			foreach ( (array) ( $overrides['entities'] ?? [] ) as $ek => $ent ) {
				if ( is_array( $ent ) && ! empty( $ent['@type'] ) && is_string( $ent['@type'] ) ) {
					$policies[ (string) $ek ] = Tool_Schema::get_rich_result_policy( $ent['@type'] );
				}
			}
		}

		return [
			'post_id'               => $post->ID,
			'seo_provider'          => $this->adapter->get_provider_name(),
			'overrides'             => $overrides,
			'rich_result_policies'  => $policies,
			'provider_schema_keys'  => $keys,
			'rank_math_schema_keys' => $keys,
			'content_trust'         => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function upsert_entity( int $post_id, array $args ) {
		$scope_check = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_unlocked( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$entity_key  = isset( $args['entity_key'] ) && is_string( $args['entity_key'] ) ? sanitize_key( $args['entity_key'] ) : '';
		$schema_type = isset( $args['schema_type'] ) && is_string( $args['schema_type'] ) ? trim( $args['schema_type'] ) : '';
		$fields      = isset( $args['fields'] ) && is_array( $args['fields'] ) ? $args['fields'] : [];

		if ( '' === $entity_key ) {
			return new WP_Error( 'mcp_missing_entity_key', 'entity_key is required for upsert_entity.' );
		}

		if ( ! in_array( $schema_type, self::ALLOWED_TYPES, true ) ) {
			return new WP_Error(
				'mcp_disallowed_schema_type',
				sprintf( 'Schema type "%s" is not allowed. Allowed types: %s.', $schema_type, implode( ', ', self::ALLOWED_TYPES ) )
			);
		}

		$old_overrides   = Schema_Runtime::get_overrides( $post->ID );
		$allow_duplicate = ! empty( $args['allow_duplicate'] );
		if ( ! $allow_duplicate && 'native' !== $this->adapter->get_provider_name() ) {
			$disabled_lc   = array_map( 'strtolower', (array) ( $old_overrides['disabled_types'] ?? [] ) );
			$active_types  = [];
			foreach ( $this->adapter->get_post_schemas( $post->ID ) as $schema_node ) {
				if ( is_array( $schema_node ) && ! empty( $schema_node['@type'] ) ) {
					foreach ( (array) $schema_node['@type'] as $st ) {
						$active_types[] = strtolower( (string) $st );
					}
				}
			}
			foreach ( $this->adapter->get_post_schema_keys( $post->ID ) as $skey ) {
				$stripped       = (string) preg_replace( '/^(rank_math_schema_|_seopress_pro_rich_snippets_|aioseo_schema_)/i', '', (string) $skey );
				$active_types[] = strtolower( $stripped );
			}
			$type_lc = strtolower( $schema_type );
			if ( in_array( $type_lc, $active_types, true ) && ! in_array( $type_lc, $disabled_lc, true ) ) {
				return new WP_Error(
					'mcp_schema_conflict',
					sprintf(
						'Active SEO provider (%s) already outputs "%s" schema on post #%d. Disable it first or pass allow_duplicate=true.',
						$this->adapter->get_provider_name(),
						$schema_type,
						$post->ID
					)
				);
			}
		}

		$built = $this->build_schema_entity( $schema_type, $fields );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		if ( $allow_duplicate ) {
			$built['_allow_duplicate'] = true;
		}

		$new_overrides = $old_overrides;
		$new_overrides['entities'][ $entity_key ] = $built;

		$res = $this->commit_overrides( $post->ID, $old_overrides, $new_overrides, Guard::RISK_MEDIUM );
		if ( is_array( $res ) && class_exists( Tool_Schema::class ) ) {
			$res['rich_result_policy'] = Tool_Schema::get_rich_result_policy( $schema_type );
		}
		return $res;
	}

	/**
	 * @return array|WP_Error
	 */
	private function disable_entity( int $post_id, array $args ) {
		$scope_check = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_unlocked( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$target_type = isset( $args['target_type'] ) && is_string( $args['target_type'] ) ? trim( $args['target_type'] ) : '';
		$target_id   = isset( $args['target_id_contains'] ) && is_string( $args['target_id_contains'] ) ? trim( $args['target_id_contains'] ) : '';

		if ( '' === $target_type && '' === $target_id ) {
			return new WP_Error( 'mcp_missing_disable_target', 'Provide target_type and/or target_id_contains.' );
		}

		if ( '' !== $target_type && in_array( $target_type, self::PROTECTED_DISABLE_TYPES, true ) ) {
			return new WP_Error(
				'mcp_protected_schema_type',
				sprintf( 'Disabling core schema type "%s" is forbidden.', $target_type )
			);
		}

		if ( '' !== $target_id ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $target_id, 'UTF-8' ) : strlen( $target_id );
			if ( $len < 3 || '/' === $target_id || false !== strpos( $target_id, '://' ) ) {
				return new WP_Error(
					'mcp_overbroad_disable_pattern',
					'target_id_contains pattern is too broad. Provide at least 3 characters without "/" or "://".'
				);
			}
		}

		$old_overrides = Schema_Runtime::get_overrides( $post->ID );
		$new_overrides = $old_overrides;

		if ( '' !== $target_type && ! in_array( $target_type, $new_overrides['disabled_types'], true ) ) {
			$new_overrides['disabled_types'][] = sanitize_text_field( $target_type );
		}

		if ( '' !== $target_id && ! in_array( $target_id, $new_overrides['disabled_ids'], true ) ) {
			$new_overrides['disabled_ids'][] = sanitize_text_field( $target_id );
		}

		return $this->commit_overrides( $post->ID, $old_overrides, $new_overrides, Guard::RISK_HIGH );
	}

	/**
	 * @return array|WP_Error
	 */
	private function clear_overrides( int $post_id ) {
		$scope_check = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_unlocked( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$old_overrides = Schema_Runtime::get_overrides( $post->ID );
		$new_overrides = [
			'disabled_types' => [],
			'disabled_ids'   => [],
			'entities'       => [],
			'text_patches'   => [],
		];

		return $this->commit_overrides( $post->ID, $old_overrides, $new_overrides, Guard::RISK_HIGH );
	}

	/**
	 * Patch safe text fields (headline, name, description, alternateName) on existing JSON-LD nodes.
	 *
	 * @return array|WP_Error
	 */
	private function patch_entity_text( int $post_id, array $args ) {
		$scope_check = $this->guard->require_scope( 'meta_write' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$post = $this->validate_writable_unlocked( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$patch_key  = isset( $args['patch_key'] ) && is_string( $args['patch_key'] ) ? sanitize_key( $args['patch_key'] ) : '';
		$target_type = isset( $args['target_type'] ) && is_string( $args['target_type'] ) ? trim( sanitize_text_field( $args['target_type'] ) ) : '';
		$target_id   = isset( $args['target_id_contains'] ) && is_string( $args['target_id_contains'] ) ? trim( sanitize_text_field( $args['target_id_contains'] ) ) : '';
		$raw_fields  = isset( $args['text_fields'] ) && is_array( $args['text_fields'] ) ? $args['text_fields'] : [];

		if ( '' === $patch_key ) {
			return new WP_Error( 'mcp_missing_patch_key', 'patch_key is required for patch_entity_text.' );
		}

		if ( '' === $target_type && '' === $target_id ) {
			return new WP_Error( 'mcp_missing_patch_target', 'Provide target_type and/or target_id_contains for patch_entity_text.' );
		}

		if ( empty( $raw_fields ) ) {
			return new WP_Error( 'mcp_empty_patch_fields', 'text_fields must contain at least one allowed text field.' );
		}

		$clean_fields = [];
		foreach ( $raw_fields as $k => $v ) {
			$key_str = (string) $k;
			if ( ! in_array( $key_str, self::ALLOWED_PATCH_TEXT_FIELDS, true ) ) {
				return new WP_Error(
					'mcp_invalid_patch_field',
					sprintf( 'Field "%s" is not allowed in text_fields. Allowed: %s.', $key_str, implode( ', ', self::ALLOWED_PATCH_TEXT_FIELDS ) )
				);
			}
			if ( ! is_string( $v ) ) {
				continue;
			}
			$sanitized = 'description' === $key_str
				? trim( sanitize_textarea_field( wp_strip_all_tags( $v ) ) )
				: trim( sanitize_text_field( wp_strip_all_tags( $v ) ) );
			$sanitized = function_exists( 'mb_substr' ) ? mb_substr( $sanitized, 0, 500 ) : substr( $sanitized, 0, 500 );
			if ( '' !== $sanitized ) {
				$clean_fields[ $key_str ] = $sanitized;
			}
		}

		if ( empty( $clean_fields ) ) {
			return new WP_Error( 'mcp_empty_patch_fields', 'text_fields must contain at least one non-empty string value.' );
		}

		$old_overrides = Schema_Runtime::get_overrides( $post->ID );
		$new_overrides = $old_overrides;
		if ( ! isset( $new_overrides['text_patches'] ) || ! is_array( $new_overrides['text_patches'] ) ) {
			$new_overrides['text_patches'] = [];
		}

		$patch_entry = [
			'text_fields' => $clean_fields,
		];
		if ( '' !== $target_type ) {
			$patch_entry['target_type'] = $target_type;
		}
		if ( '' !== $target_id ) {
			$patch_entry['target_id_contains'] = $target_id;
		}

		$new_overrides['text_patches'][ $patch_key ] = $patch_entry;

		return $this->commit_overrides( $post->ID, $old_overrides, $new_overrides, Guard::RISK_MEDIUM );
	}

	/**
	 * @return \WP_Post|WP_Error
	 */
	private function validate_writable_unlocked( int $post_id ) {
		$post = $this->guard->validate_post_access( $post_id, true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $this->guard->is_post_locked( $post->ID ) ) {
			return new WP_Error( 'mcp_post_locked', 'Post is currently being edited by another user in WordPress.' );
		}

		return $post;
	}

	/**
	 * @return array|WP_Error
	 */
	private function commit_overrides( int $post_id, array $old_overrides, array $new_overrides, string $risk ) {
		$old_json = (string) wp_json_encode( $old_overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$new_json = (string) wp_json_encode( $new_overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( $old_json === $new_json ) {
			return [
				'post_id' => $post_id,
				'status'  => 'unchanged',
			];
		}

		if ( $this->guard->should_stage_changes( $risk, $post_id ) ) {
			$log_id = $this->logger->record(
				'manage_schema_graph',
				$post_id,
				'schema:override',
				$old_json,
				$new_json,
				\WP_SEO_MCP\Security\Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => $risk ]
			);

			return [
				'post_id'   => $post_id,
				'status'    => 'staged_for_approval',
				'risk'      => $risk,
				'log_id'    => $log_id,
				'overrides' => $new_overrides,
			];
		}

		$exec = Atomic_Lock::with_post_lock(
			$post_id,
			fn() => $this->logger->execute_live_mutation(
				'manage_schema_graph',
				$post_id,
				'schema:override',
				$old_json,
				$new_json,
				[ 'risk_level' => $risk ]
			)
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		return [
			'post_id'      => $post_id,
			'status'       => 'applied',
			'risk'         => $risk,
			'log_id'       => $exec['log_id'],
			'overrides'    => $new_overrides,
			'verification' => $exec['verification'],
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function build_schema_entity( string $type, array $fields ) {
		switch ( $type ) {
			case 'FAQPage':
				$questions = isset( $fields['questions'] ) && is_array( $fields['questions'] ) ? $fields['questions'] : [];
				$main      = [];
				foreach ( $questions as $qa ) {
					if ( ! is_array( $qa ) ) {
						continue;
					}
					$q = sanitize_text_field( (string) ( $qa['question'] ?? '' ) );
					$a = sanitize_textarea_field( (string) ( $qa['answer'] ?? '' ) );
					if ( '' !== $q && '' !== $a ) {
						$main[] = [
							'@type'          => 'Question',
							'name'           => $q,
							'acceptedAnswer' => [
								'@type' => 'Answer',
								'text'  => $a,
							],
						];
					}
				}
				if ( empty( $main ) ) {
					return new WP_Error( 'mcp_invalid_faq_fields', 'FAQPage requires at least one non-empty {question, answer} item in fields.questions.' );
				}
				return [
					'@type'      => 'FAQPage',
					'mainEntity' => $main,
				];

			case 'Person':
				$name = sanitize_text_field( (string) ( $fields['name'] ?? '' ) );
				if ( '' === $name ) {
					return new WP_Error( 'mcp_missing_person_name', 'Person schema requires fields.name.' );
				}
				$entity = [
					'@type' => 'Person',
					'name'  => $name,
				];
				foreach ( [ 'alternateName', 'jobTitle', 'telephone' ] as $k ) {
					if ( ! empty( $fields[ $k ] ) && is_string( $fields[ $k ] ) ) {
						$entity[ $k ] = sanitize_text_field( $fields[ $k ] );
					}
				}
				if ( ! empty( $fields['description'] ) && is_string( $fields['description'] ) ) {
					$entity['description'] = sanitize_textarea_field( $fields['description'] );
				}
				foreach ( [ 'image', 'url' ] as $uk ) {
					if ( ! empty( $fields[ $uk ] ) && is_string( $fields[ $uk ] ) ) {
						$safe_url = $this->sanitize_http_url( $fields[ $uk ] );
						if ( '' !== $safe_url ) {
							$entity[ $uk ] = $safe_url;
						}
					}
				}
				if ( ! empty( $fields['worksFor'] ) && is_string( $fields['worksFor'] ) ) {
					$wf = trim( $fields['worksFor'] );
					if ( 0 === strpos( $wf, 'http' ) || 0 === strpos( $wf, '#' ) ) {
						$entity['worksFor'] = [ '@id' => sanitize_text_field( $wf ) ];
					} else {
						$entity['worksFor'] = [
							'@type' => 'Organization',
							'name'  => sanitize_text_field( $wf ),
						];
					}
				}
				if ( ! empty( $fields['knowsAbout'] ) && is_array( $fields['knowsAbout'] ) ) {
					$ka = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $fields['knowsAbout'] ) ) ) );
					if ( ! empty( $ka ) ) {
						$entity['knowsAbout'] = $ka;
					}
				}
				if ( ! empty( $fields['sameAs'] ) && is_array( $fields['sameAs'] ) ) {
					$sa = [];
					foreach ( $fields['sameAs'] as $u ) {
						if ( is_string( $u ) ) {
							$clean = $this->sanitize_http_url( $u );
							if ( '' !== $clean ) {
								$sa[] = $clean;
							}
						}
					}
					if ( ! empty( $sa ) ) {
						$entity['sameAs'] = $sa;
					}
				}
				return $entity;

			case 'Course':
				$name = sanitize_text_field( (string) ( $fields['name'] ?? '' ) );
				$desc = sanitize_textarea_field( (string) ( $fields['description'] ?? '' ) );
				if ( '' === $name || '' === $desc ) {
					return new WP_Error( 'mcp_invalid_course_fields', 'Course schema requires fields.name and fields.description.' );
				}
				$entity = [
					'@type'       => 'Course',
					'name'        => $name,
					'description' => $desc,
					'inLanguage'  => ! empty( $fields['inLanguage'] ) && is_string( $fields['inLanguage'] )
						? sanitize_text_field( $fields['inLanguage'] )
						: self::resolve_default_language(),
				];
				if ( ! empty( $fields['provider_name'] ) && is_string( $fields['provider_name'] ) ) {
					$provider = [
						'@type' => 'Organization',
						'name'  => sanitize_text_field( $fields['provider_name'] ),
					];
					if ( ! empty( $fields['provider_url'] ) && is_string( $fields['provider_url'] ) ) {
						$p_url = $this->sanitize_http_url( $fields['provider_url'] );
						if ( '' !== $p_url ) {
							$provider['sameAs'] = $p_url;
						}
					}
					$entity['provider'] = $provider;
				}
				$allowed_modes = [ 'onsite', 'online', 'blended' ];
				if ( ! empty( $fields['courseMode'] ) && is_string( $fields['courseMode'] ) ) {
					$mode = sanitize_key( $fields['courseMode'] );
					if ( in_array( $mode, $allowed_modes, true ) ) {
						$entity['hasCourseInstance'] = [
							'@type'      => 'CourseInstance',
							'courseMode' => $mode,
						];
					}
				}
				if ( ! empty( $fields['instructor_name'] ) && is_string( $fields['instructor_name'] ) ) {
					$entity['instructor'] = [
						'@type' => 'Person',
						'name'  => sanitize_text_field( $fields['instructor_name'] ),
					];
				}
				if ( ! empty( $fields['audience'] ) && is_string( $fields['audience'] ) ) {
					$entity['audience'] = [
						'@type'        => 'Audience',
						'audienceType' => sanitize_text_field( $fields['audience'] ),
					];
				}
				return $entity;

			case 'LocalBusiness':
			case 'EducationalOrganization':
				$name = sanitize_text_field( (string) ( $fields['name'] ?? '' ) );
				if ( '' === $name ) {
					return new WP_Error( 'mcp_missing_org_name', sprintf( '%s schema requires fields.name.', $type ) );
				}
				$entity = [
					'@type' => $type,
					'name'  => $name,
				];
				if ( ! empty( $fields['description'] ) && is_string( $fields['description'] ) ) {
					$entity['description'] = sanitize_textarea_field( $fields['description'] );
				}
				if ( ! empty( $fields['telephone'] ) && is_string( $fields['telephone'] ) ) {
					$entity['telephone'] = sanitize_text_field( $fields['telephone'] );
				}
				foreach ( [ 'url', 'image' ] as $uk ) {
					if ( ! empty( $fields[ $uk ] ) && is_string( $fields[ $uk ] ) ) {
						$safe_url = $this->sanitize_http_url( $fields[ $uk ] );
						if ( '' !== $safe_url ) {
							$entity[ $uk ] = $safe_url;
						}
					}
				}
				if ( ! empty( $fields['address'] ) ) {
					if ( is_string( $fields['address'] ) ) {
						$entity['address'] = sanitize_text_field( $fields['address'] );
					} elseif ( is_array( $fields['address'] ) ) {
						$addr = [ '@type' => 'PostalAddress' ];
						foreach ( [ 'streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry' ] as $ak ) {
							if ( ! empty( $fields['address'][ $ak ] ) && is_string( $fields['address'][ $ak ] ) ) {
								$addr[ $ak ] = sanitize_text_field( $fields['address'][ $ak ] );
							}
						}
						$entity['address'] = $addr;
					}
				}
				if ( ! empty( $fields['sameAs'] ) && is_array( $fields['sameAs'] ) ) {
					$sa = [];
					foreach ( $fields['sameAs'] as $u ) {
						if ( is_string( $u ) ) {
							$clean = $this->sanitize_http_url( $u );
							if ( '' !== $clean ) {
								$sa[] = $clean;
							}
						}
					}
					if ( ! empty( $sa ) ) {
						$entity['sameAs'] = $sa;
					}
				}
				return $entity;

			case 'Article':
			case 'BlogPosting':
				$headline = trim( sanitize_text_field( wp_strip_all_tags( (string) ( $fields['headline'] ?? '' ) ) ) );
				if ( '' === $headline ) {
					return new WP_Error( 'mcp_missing_article_headline', sprintf( '%s schema requires fields.headline.', $type ) );
				}
				$entity = [
					'@type'      => $type,
					'headline'   => $headline,
					'inLanguage' => ! empty( $fields['inLanguage'] ) && is_string( $fields['inLanguage'] )
						? sanitize_text_field( $fields['inLanguage'] )
						: self::resolve_default_language(),
				];
				if ( ! empty( $fields['description'] ) && is_string( $fields['description'] ) ) {
					$entity['description'] = sanitize_textarea_field( wp_strip_all_tags( $fields['description'] ) );
				}
				if ( ! empty( $fields['author_name'] ) && is_string( $fields['author_name'] ) ) {
					$entity['author'] = [
						'@type' => 'Person',
						'name'  => sanitize_text_field( wp_strip_all_tags( $fields['author_name'] ) ),
					];
				}
				if ( ! empty( $fields['keywords'] ) && is_array( $fields['keywords'] ) ) {
					$kw = [];
					foreach ( $fields['keywords'] as $item ) {
						if ( is_string( $item ) ) {
							$clean_kw = trim( sanitize_text_field( wp_strip_all_tags( $item ) ) );
							if ( '' !== $clean_kw ) {
								$kw[] = $clean_kw;
							}
						}
					}
					if ( ! empty( $kw ) ) {
						$entity['keywords'] = array_values( array_unique( $kw ) );
					}
				}
				return $entity;

			case 'HowTo':
				$name = trim( sanitize_text_field( wp_strip_all_tags( (string) ( $fields['name'] ?? '' ) ) ) );
				if ( '' === $name ) {
					return new WP_Error( 'mcp_missing_howto_name', 'HowTo schema requires fields.name.' );
				}
				$raw_steps = isset( $fields['steps'] ) && is_array( $fields['steps'] ) ? $fields['steps'] : [];
				$steps     = [];
				foreach ( $raw_steps as $step ) {
					if ( ! is_array( $step ) ) {
						continue;
					}
					$s_name = trim( sanitize_text_field( wp_strip_all_tags( (string) ( $step['name'] ?? '' ) ) ) );
					$s_text = trim( sanitize_textarea_field( wp_strip_all_tags( (string) ( $step['text'] ?? '' ) ) ) );
					if ( '' === $s_name || '' === $s_text ) {
						continue;
					}
					$steps[] = [
						'@type' => 'HowToStep',
						'name'  => $s_name,
						'text'  => $s_text,
					];
				}
				if ( empty( $steps ) ) {
					return new WP_Error( 'mcp_missing_howto_steps', 'HowTo schema requires at least one valid {name, text} entry in fields.steps.' );
				}
				$entity = [
					'@type' => 'HowTo',
					'name'  => $name,
					'step'  => $steps,
				];
				if ( ! empty( $fields['description'] ) && is_string( $fields['description'] ) ) {
					$entity['description'] = sanitize_textarea_field( wp_strip_all_tags( $fields['description'] ) );
				}
				return $entity;

			case 'Service':
				$name = trim( sanitize_text_field( wp_strip_all_tags( (string) ( $fields['name'] ?? '' ) ) ) );
				if ( '' === $name ) {
					return new WP_Error( 'mcp_missing_service_name', 'Service schema requires fields.name.' );
				}
				$entity = [
					'@type' => 'Service',
					'name'  => $name,
				];
				if ( ! empty( $fields['description'] ) && is_string( $fields['description'] ) ) {
					$entity['description'] = sanitize_textarea_field( wp_strip_all_tags( $fields['description'] ) );
				}
				if ( ! empty( $fields['serviceType'] ) && is_string( $fields['serviceType'] ) ) {
					$entity['serviceType'] = sanitize_text_field( wp_strip_all_tags( $fields['serviceType'] ) );
				}
				if ( ! empty( $fields['areaServed'] ) && is_string( $fields['areaServed'] ) ) {
					$entity['areaServed'] = sanitize_text_field( wp_strip_all_tags( $fields['areaServed'] ) );
				}
				if ( ! empty( $fields['provider_name'] ) && is_string( $fields['provider_name'] ) ) {
					$provider = [
						'@type' => 'Organization',
						'name'  => sanitize_text_field( wp_strip_all_tags( $fields['provider_name'] ) ),
					];
					if ( ! empty( $fields['provider_url'] ) && is_string( $fields['provider_url'] ) ) {
						$safe_url = $this->sanitize_http_url( $fields['provider_url'] );
						if ( '' !== $safe_url ) {
							$provider['url'] = $safe_url;
						}
					}
					$entity['provider'] = $provider;
				}
				return $entity;

			case 'Organization':
				$name = trim( sanitize_text_field( wp_strip_all_tags( (string) ( $fields['name'] ?? '' ) ) ) );
				if ( '' === $name ) {
					return new WP_Error( 'mcp_missing_org_name', 'Organization schema requires fields.name.' );
				}
				$entity = [
					'@type' => 'Organization',
					'name'  => $name,
				];
				foreach ( [ 'url', 'logo' ] as $uk ) {
					if ( ! empty( $fields[ $uk ] ) && is_string( $fields[ $uk ] ) ) {
						$safe_url = $this->sanitize_http_url( $fields[ $uk ] );
						if ( '' !== $safe_url ) {
							$entity[ $uk ] = $safe_url;
						}
					}
				}
				if ( ! empty( $fields['telephone'] ) && is_string( $fields['telephone'] ) ) {
					$entity['telephone'] = sanitize_text_field( wp_strip_all_tags( $fields['telephone'] ) );
				}
				if ( ! empty( $fields['sameAs'] ) && is_array( $fields['sameAs'] ) ) {
					$sa = [];
					foreach ( $fields['sameAs'] as $u ) {
						if ( is_string( $u ) ) {
							$clean = $this->sanitize_http_url( $u );
							if ( '' !== $clean ) {
								$sa[] = $clean;
							}
						}
					}
					if ( ! empty( $sa ) ) {
						$entity['sameAs'] = $sa;
					}
				}
				return $entity;
		}

		return new WP_Error( 'mcp_disallowed_schema_type', 'Unsupported schema type.' );
	}

	private function sanitize_http_url( string $url ): string {
		$trimmed = trim( $url );
		if ( 0 === stripos( $trimmed, 'javascript:' ) || 0 === stripos( $trimmed, 'data:' ) ) {
			return '';
		}
		$clean = esc_url_raw( $trimmed );
		if ( '' === $clean ) {
			return '';
		}
		$scheme = strtolower( (string) wp_parse_url( $clean, PHP_URL_SCHEME ) );
		return in_array( $scheme, [ 'http', 'https' ], true ) ? $clean : '';
	}

	private static function resolve_default_language(): string {
		$locale = function_exists( 'get_locale' ) ? trim( (string) get_locale() ) : '';
		$lang   = '' !== $locale ? strtolower( substr( $locale, 0, 2 ) ) : '';
		return '' !== $lang ? $lang : 'en';
	}
}
