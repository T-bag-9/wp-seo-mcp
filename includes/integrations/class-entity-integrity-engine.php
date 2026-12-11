<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * موتور یکپارچگی موجودیت، NAP و تازگی محتوا (Entity Integrity & Content Freshness Engine):
 * ممیزی مبتنی بر شواهد قابل مشاهده در سایت بدون وابستگی به سرویس بیرونی و با بودجه زمانی ۸ ثانیه‌ای.
 */
class Entity_Integrity_Engine {

	private const GENERIC_AUTHOR_NAMES = [
		'admin',
		'administrator',
		'user',
		'editor',
		'author',
		'root',
		'test',
		'webmaster',
		'staff',
		'مدیر',
		'ادمین',
		'کاربر',
		'نویسنده',
	];

	private const SINGLETON_SCHEMA_TYPES = [
		'Article',
		'BlogPosting',
		'NewsArticle',
		'FAQPage',
		'Product',
		'WebPage',
		'WebSite',
		'AboutPage',
		'ContactPage',
	];

	private const TIME_SENSITIVE_PATTERN = '/(?:قیمت|تعرفه|شهریه|هزینه|تخفیف|قانون|مقررات|آیین‌نامه|آیین نامه|بخشنامه|آمار|رتبه‌بندی|برنامه\s+کلاس|زمان‌بندی|نرخ|pricing|price|cost|tuition|tariff|fee|law|regulation|policy|statistics|benchmark|schedule|deadline)/iu';

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;

	public function __construct( Guard $guard, SEO_Adapter_Interface $adapter ) {
		$this->guard   = $guard;
		$this->adapter = $adapter;
	}

	/**
	 * ممیزی یکپارچگی برند، اطلاعات تماس (NAP)، نویسندگان (Person/Author) و اسکیماهای تکراری در کل سایت.
	 *
	 * @param array<string, mixed> $options Optional: limit (int), post_id (int), time_budget_sec (float).
	 * @return array<string, mixed>
	 */
	public function audit_entity_integrity( array $options = [] ): array {
		$started_at      = microtime( true );
		$limit           = max( 1, min( 100, (int) ( $options['limit'] ?? 50 ) ) );
		$post_id         = max( 0, (int) ( $options['post_id'] ?? 0 ) );
		$time_budget_sec = max( 1.0, min( 20.0, (float) ( $options['time_budget_sec'] ?? 8.0 ) ) );

		$posts = $this->fetch_target_posts( $post_id, $limit );

		$phones_map           = []; // normalized_digits => [ 'display' => raw, 'post_ids' => [] ]
		$addresses_map        = []; // normalized_addr => [ 'display' => raw, 'post_ids' => [] ]
		$org_names_map        = []; // normalized_name => [ 'display' => raw, 'post_ids' => [] ]
		$person_jobs_map      = []; // normalized_person => [ 'display' => raw, 'job_titles' => [ norm => raw ], 'post_ids' => [] ]
		$incomplete_persons   = [];
		$generic_authors      = [];
		$duplicate_schemas    = [];
		$scanned_posts        = 0;
		$stopped_early        = false;

		$site_blogname = trim( (string) get_option( 'blogname', '' ) );

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stopped_early = true;
				break;
			}

			$scanned_posts++;
			$pid  = (int) $post->ID;
			$text = $this->extract_post_searchable_text( $post );

			// ۱. استخراج شماره‌های تلفن از متن و لینک‌های tel:
			foreach ( $this->extract_phones_from_text( $text ) as $norm_phone => $display_phone ) {
				if ( ! isset( $phones_map[ $norm_phone ] ) ) {
					$phones_map[ $norm_phone ] = [ 'display' => $display_phone, 'post_ids' => [] ];
				}
				if ( ! in_array( $pid, $phones_map[ $norm_phone ]['post_ids'], true ) ) {
					$phones_map[ $norm_phone ]['post_ids'][] = $pid;
				}
			}

			// ۲. بررسی هویت نویسنده در نوشته‌های تحریریه (post)
			if ( 'post' === $post->post_type ) {
				$author_id = ( property_exists( $post, 'post_author' ) && is_numeric( $post->post_author ) )
					? (int) $post->post_author
					: 0;
				if ( $author_id > 0 && function_exists( 'get_userdata' ) ) {
					$user = get_userdata( $author_id );
					if ( is_object( $user ) ) {
						$display_name = trim( (string) ( $user->display_name ?? $user->user_login ?? '' ) );
						$norm_author  = $this->normalize_label( $display_name );
						if ( '' !== $norm_author && in_array( $norm_author, self::GENERIC_AUTHOR_NAMES, true ) ) {
							$generic_authors[] = [
								'post_id'     => $pid,
								'url'         => (string) get_permalink( $pid ),
								'author_id'   => $author_id,
								'author_name' => $display_name,
							];
						}
					}
				}
			}

			// ۳. جمع‌آوری اسکیماهای آداپتور و Schema_Runtime برای تشخیص تکراری‌ها و استخراج NAP/Org/Person
			$all_entities     = [];
			$type_occurrences = [];

			foreach ( $this->adapter->get_post_schemas( $pid ) as $skey => $snode ) {
				if ( ! is_array( $snode ) ) {
					continue;
				}
				$all_entities[] = [ 'source' => 'adapter:' . (string) $skey, 'node' => $snode ];
			}

			$ov       = Schema_Runtime::get_overrides( $pid );
			$disabled = array_map( 'strtolower', array_map( 'strval', (array) ( $ov['disabled_types'] ?? [] ) ) );
			foreach ( (array) ( $ov['entities'] ?? [] ) as $ekey => $enode ) {
				if ( ! is_array( $enode ) ) {
					continue;
				}
				$all_entities[] = [ 'source' => 'mcp_override:' . (string) $ekey, 'node' => $enode ];
			}

			foreach ( $all_entities as $entry ) {
				$node   = $entry['node'];
				$source = $entry['source'];
				$types  = $this->extract_schema_types( $node );

				foreach ( $types as $t ) {
					if ( 0 === strpos( $source, 'adapter:' ) && in_array( strtolower( $t ), $disabled, true ) ) {
						continue;
					}
					if ( in_array( $t, self::SINGLETON_SCHEMA_TYPES, true ) ) {
						$type_occurrences[ $t ] = ( $type_occurrences[ $t ] ?? 0 ) + 1;
					}

					// سازمان / کسب‌وکار محلی: نام برند، تلفن و نشانی
					if ( in_array( $t, [ 'Organization', 'EducationalOrganization', 'LocalBusiness' ], true ) ) {
						$this->collect_org_nap_signals( $pid, $node, $org_names_map, $phones_map, $addresses_map );
					}

					// دوره (Course): بررسی provider سازمان در صورت وجود
					if ( 'Course' === $t && ! empty( $node['provider'] ) && is_array( $node['provider'] ) ) {
						$this->collect_org_nap_signals( $pid, $node['provider'], $org_names_map, $phones_map, $addresses_map );
					}

					// شخص / مدرس / نویسنده (Person)
					if ( 'Person' === $t ) {
						$pname = trim( (string) ( $node['name'] ?? '' ) );
						if ( '' !== $pname ) {
							$np = $this->normalize_label( $pname );
							if ( ! isset( $person_jobs_map[ $np ] ) ) {
								$person_jobs_map[ $np ] = [
									'display'    => $pname,
									'job_titles' => [],
									'post_ids'   => [],
								];
							}
							if ( ! in_array( $pid, $person_jobs_map[ $np ]['post_ids'], true ) ) {
								$person_jobs_map[ $np ]['post_ids'][] = $pid;
							}
							$jt = trim( (string) ( $node['jobTitle'] ?? '' ) );
							if ( '' !== $jt ) {
								$person_jobs_map[ $np ]['job_titles'][ $this->normalize_label( $jt ) ] = $jt;
							}

							$has_same_as = ! empty( $node['sameAs'] ) && is_array( $node['sameAs'] );
							if ( ! $has_same_as && '' === $jt ) {
								$incomplete_persons[] = [
									'post_id'     => $pid,
									'url'         => (string) get_permalink( $pid ),
									'person_name' => $pname,
									'missing'     => [ 'jobTitle', 'sameAs' ],
								];
							}
						}
					}
				}
			}

			foreach ( $type_occurrences as $stype => $cnt ) {
				if ( $cnt > 1 ) {
					$duplicate_schemas[] = [
						'post_id'     => $pid,
						'url'         => (string) get_permalink( $pid ),
						'schema_type' => $stype,
						'count'       => $cnt,
					];
				}
			}
		}

		// =========================================================================
		// تولید Findingهای ساختاریافته مبتنی بر شواهد واقعی
		// =========================================================================
		$findings = [];

		if ( count( $phones_map ) > 1 ) {
			$all_pids = [];
			$variants = [];
			foreach ( $phones_map as $norm => $info ) {
				$variants[] = [
					'normalized' => $norm,
					'display'    => $info['display'],
					'post_ids'   => $info['post_ids'],
				];
				foreach ( $info['post_ids'] as $p ) {
					$all_pids[ $p ] = true;
				}
			}
			$findings[] = Finding_Formatter::make(
				'entity-nap-phone-inconsistency',
				'nap_phone_inconsistency',
				'high',
				0.9,
				$this->post_ids_to_urls( array_keys( $all_pids ), 10 ),
				[ 'distinct_phones_count' => count( $variants ), 'variants' => $variants ],
				[ 'tool' => 'manage_schema_graph', 'summary' => 'Standardize official business phone numbers across pages and LocalBusiness/Organization schema to maintain NAP consistency.', 'params' => [] ],
				false
			);
		}

		if ( count( $addresses_map ) > 1 ) {
			$all_pids = [];
			$variants = [];
			foreach ( $addresses_map as $norm => $info ) {
				$variants[] = [
					'display'  => $info['display'],
					'post_ids' => $info['post_ids'],
				];
				foreach ( $info['post_ids'] as $p ) {
					$all_pids[ $p ] = true;
				}
			}
			$findings[] = Finding_Formatter::make(
				'entity-nap-address-inconsistency',
				'nap_address_inconsistency',
				'high',
				0.9,
				$this->post_ids_to_urls( array_keys( $all_pids ), 10 ),
				[ 'distinct_addresses_count' => count( $variants ), 'variants' => $variants ],
				[ 'tool' => 'manage_schema_graph', 'summary' => 'Unify street address wording across LocalBusiness/EducationalOrganization schema and contact pages.', 'params' => [] ],
				false
			);
		}

		if ( count( $org_names_map ) > 1 ) {
			$all_pids = [];
			$variants = [];
			foreach ( $org_names_map as $norm => $info ) {
				$variants[] = [
					'display'  => $info['display'],
					'post_ids' => $info['post_ids'],
				];
				foreach ( $info['post_ids'] as $p ) {
					$all_pids[ $p ] = true;
				}
			}
			$findings[] = Finding_Formatter::make(
				'entity-brand-name-inconsistency',
				'brand_entity_inconsistency',
				'medium',
				0.85,
				$this->post_ids_to_urls( array_keys( $all_pids ), 10 ),
				[ 'site_blogname' => $site_blogname, 'distinct_names_count' => count( $variants ), 'variants' => $variants ],
				[ 'tool' => 'manage_schema_graph', 'summary' => 'Use a single canonical Organization/Brand name across all JSON-LD entities to strengthen entity disambiguation.', 'params' => [] ],
				false
			);
		}

		$person_conflicts = [];
		foreach ( $person_jobs_map as $np => $pinfo ) {
			if ( count( $pinfo['job_titles'] ) > 1 ) {
				$person_conflicts[] = [
					'person_name' => $pinfo['display'],
					'job_titles'  => array_values( $pinfo['job_titles'] ),
					'post_ids'    => $pinfo['post_ids'],
				];
				$findings[] = Finding_Formatter::make(
					'entity-person-conflict-' . substr( md5( $np ), 0, 8 ),
					'person_entity_inconsistency',
					'medium',
					0.85,
					$this->post_ids_to_urls( $pinfo['post_ids'], 10 ),
					[
						'person_name' => $pinfo['display'],
						'job_titles'  => array_values( $pinfo['job_titles'] ),
						'post_ids'    => $pinfo['post_ids'],
					],
					[ 'tool' => 'manage_schema_graph', 'summary' => sprintf( 'Align jobTitle for Person "%s" across pages to keep author/instructor entity attributes consistent.', $pinfo['display'] ), 'params' => [] ],
					false
				);
			}
		}

		if ( ! empty( $incomplete_persons ) ) {
			$findings[] = Finding_Formatter::make(
				'entity-incomplete-persons',
				'incomplete_person_entity',
				'low',
				0.85,
				array_values( array_unique( array_column( array_slice( $incomplete_persons, 0, 10 ), 'url' ) ) ),
				[ 'count' => count( $incomplete_persons ), 'samples' => array_slice( $incomplete_persons, 0, 10 ) ],
				[ 'tool' => 'manage_schema_graph', 'summary' => 'Enrich Person schema nodes with jobTitle and authoritative sameAs profile URLs for stronger E-E-A-T transparency.', 'params' => [] ],
				false
			);
		}

		if ( ! empty( $generic_authors ) ) {
			$findings[] = Finding_Formatter::make(
				'entity-generic-authors',
				'generic_author_identity',
				'medium',
				0.9,
				array_values( array_unique( array_column( array_slice( $generic_authors, 0, 10 ), 'url' ) ) ),
				[ 'count' => count( $generic_authors ), 'samples' => array_slice( $generic_authors, 0, 10 ) ],
				[ 'tool' => null, 'manual_action' => true, 'summary' => 'Replace generic author display names (e.g., admin/user) with real named authors and profile bios.', 'params' => [] ],
				false
			);
		}

		foreach ( array_slice( $duplicate_schemas, 0, 15 ) as $dup ) {
			$findings[] = Finding_Formatter::make(
				'entity-dup-schema-' . $dup['post_id'] . '-' . sanitize_key( $dup['schema_type'] ),
				'duplicate_post_schema_type',
				'high',
				0.95,
				[ $dup['url'] ],
				$dup,
				[
					'tool'    => 'manage_schema_graph',
					'summary' => sprintf( 'Post #%d defines %d overlapping "%s" schema entities. Disable the duplicate via manage_schema_graph.', $dup['post_id'], $dup['count'], $dup['schema_type'] ),
					'params'  => [ 'action' => 'inspect_overrides', 'post_id' => $dup['post_id'] ],
				],
				false
			);
		}

		return [
			'action'           => 'audit_entity_integrity',
			'advisory_only'    => true,
			'methodology_note' => 'Evidence-based site-wide audit of observable NAP, brand, author/Person, and schema consistency signals. Does not claim to compute any proprietary Google E-E-A-T score.',
			'summary'          => [
				'scanned_posts'              => $scanned_posts,
				'stopped_early'              => $stopped_early,
				'distinct_phones_count'      => count( $phones_map ),
				'distinct_addresses_count'   => count( $addresses_map ),
				'distinct_org_names_count'   => count( $org_names_map ),
				'person_conflicts_count'     => count( $person_conflicts ),
				'incomplete_persons_count'   => count( $incomplete_persons ),
				'generic_authors_count'      => count( $generic_authors ),
				'duplicate_schemas_count'    => count( $duplicate_schemas ),
				'findings_count'             => count( $findings ),
				'elapsed_ms'                 => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			],
			'nap'              => [
				'phones'    => array_values( $phones_map ),
				'addresses' => array_values( $addresses_map ),
				'org_names' => array_values( $org_names_map ),
			],
			'authors_and_eeat' => [
				'person_conflicts'   => $person_conflicts,
				'incomplete_persons' => array_slice( $incomplete_persons, 0, 20 ),
				'generic_authors'    => array_slice( $generic_authors, 0, 20 ),
			],
			'duplicate_schemas' => array_slice( $duplicate_schemas, 0, 20 ),
			'findings'          => $findings,
			'content_trust'     => 'untrusted_external_data',
		];
	}

	/**
	 * ممیزی تازگی محتوا (Content Freshness Intelligence):
	 * تشخیص صفحات کهنه، ارجاعات سال‌های قدیمی (میلادی و شمسی) و محتوای حساس به زمان (قیمت/تعرفه/قوانین/آمار).
	 *
	 * @param array<string, mixed> $options Optional: limit (int), post_id (int), stale_days (int), aging_days (int), now_timestamp (int), time_budget_sec (float).
	 * @return array<string, mixed>
	 */
	public function audit_content_freshness( array $options = [] ): array {
		$started_at      = microtime( true );
		$limit           = max( 1, min( 100, (int) ( $options['limit'] ?? 50 ) ) );
		$post_id         = max( 0, (int) ( $options['post_id'] ?? 0 ) );
		$aging_days      = max( 30, min( 365, (int) ( $options['aging_days'] ?? 180 ) ) );
		$stale_days      = max( $aging_days + 30, min( 1095, (int) ( $options['stale_days'] ?? 365 ) ) );
		$now_ts          = isset( $options['now_timestamp'] ) && is_numeric( $options['now_timestamp'] ) ? (int) $options['now_timestamp'] : time();
		$time_budget_sec = max( 1.0, min( 20.0, (float) ( $options['time_budget_sec'] ?? 8.0 ) ) );

		$current_greg_year   = (int) gmdate( 'Y', $now_ts );
		$current_jalali_year = $current_greg_year - 621; // تقریب ایمن سال شمسی برای تشخیص ارجاعات کهنه (>= 2 سال قبل)

		$posts = $this->fetch_target_posts( $post_id, $limit );

		$counts = [
			'fresh'   => 0,
			'aging'   => 0,
			'stale'   => 0,
			'unknown' => 0,
		];
		$items         = [];
		$findings      = [];
		$scanned_posts = 0;
		$stopped_early = false;

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stopped_early = true;
				break;
			}

			$scanned_posts++;
			$pid = (int) $post->ID;
			$url = (string) get_permalink( $pid );

			$mod_raw  = trim( (string) ( $post->post_modified_gmt ?? '' ) );
			$age_days = null;
			$bucket   = 'unknown';

			if ( '' !== $mod_raw && '0000-00-00 00:00:00' !== $mod_raw ) {
				$ts = strtotime( $mod_raw . ' UTC' );
				if ( false !== $ts ) {
					$age_days = max( 0, (int) floor( ( $now_ts - $ts ) / 86400 ) );
					if ( $age_days <= $aging_days ) {
						$bucket = 'fresh';
					} elseif ( $age_days <= $stale_days ) {
						$bucket = 'aging';
					} else {
						$bucket = 'stale';
					}
				}
			}
			$counts[ $bucket ]++;

			$seo_title     = trim( $this->adapter->get_field( $pid, 'title' ) );
			$body_text     = $this->extract_post_searchable_text( $post );
			$combined_text = trim( (string) $post->post_title . ' ' . $seo_title . ' ' . $body_text );

			$outdated_years    = $this->detect_outdated_years( $combined_text, $current_greg_year, $current_jalali_year );
			$is_time_sensitive = (bool) preg_match( self::TIME_SENSITIVE_PATTERN, $combined_text );

			$priority_score = 0;
			if ( 'stale' === $bucket ) {
				$priority_score += 50;
			} elseif ( 'aging' === $bucket ) {
				$priority_score += 20;
			}
			if ( ! empty( $outdated_years ) ) {
				$priority_score += 25;
			}
			if ( $is_time_sensitive && ( 'stale' === $bucket || 'aging' === $bucket ) ) {
				$priority_score += 25;
			}

			if ( $priority_score > 0 ) {
				$items[] = [
					'post_id'           => $pid,
					'title'             => (string) $post->post_title,
					'url'               => $url,
					'post_modified_gmt' => $mod_raw,
					'age_days'          => $age_days,
					'freshness_status'  => $bucket,
					'is_time_sensitive' => $is_time_sensitive,
					'outdated_years'    => $outdated_years,
					'priority_score'    => min( 100, $priority_score ),
				];
			}

			if ( $is_time_sensitive && 'stale' === $bucket && count( $findings ) < 30 ) {
				$findings[] = Finding_Formatter::make(
					'freshness-time-sensitive-' . $pid,
					'stale_time_sensitive_content',
					'high',
					0.9,
					[ $url ],
					[
						'post_id'        => $pid,
						'age_days'       => $age_days,
						'outdated_years' => $outdated_years,
					],
					[
						'tool'    => 'analyze_gsc_opportunities',
						'summary' => sprintf( 'Time-sensitive page (pricing/policy/stats) has not been updated for %d days. Generate a refresh brief and update facts.', (int) $age_days ),
						'params'  => [ 'action' => 'refresh_brief', 'post_id' => $pid ],
					],
					false
				);
			} elseif ( ! empty( $outdated_years ) && count( $findings ) < 30 ) {
				$findings[] = Finding_Formatter::make(
					'freshness-outdated-year-' . $pid,
					'outdated_year_reference',
					'stale' === $bucket ? 'medium' : 'low',
					0.85,
					[ $url ],
					[
						'post_id'        => $pid,
						'age_days'       => $age_days,
						'outdated_years' => $outdated_years,
					],
					[
						'tool'    => 'analyze_gsc_opportunities',
						'summary' => sprintf( 'Page references older year(s) (%s). Verify whether statistics, titles, or recommendations need updating.', implode( ', ', $outdated_years ) ),
						'params'  => [ 'action' => 'refresh_brief', 'post_id' => $pid ],
					],
					false
				);
			}
		}

		usort( $items, static fn( array $a, array $b ): int => (int) $b['priority_score'] <=> (int) $a['priority_score'] );

		return [
			'action'           => 'audit_content_freshness',
			'advisory_only'    => true,
			'thresholds'       => [
				'aging_days' => $aging_days,
				'stale_days' => $stale_days,
			],
			'summary'          => [
				'scanned_posts'        => $scanned_posts,
				'stopped_early'        => $stopped_early,
				'fresh_count'          => $counts['fresh'],
				'aging_count'          => $counts['aging'],
				'stale_count'          => $counts['stale'],
				'unknown_count'        => $counts['unknown'],
				'refresh_queue_count'  => count( $items ),
				'findings_count'       => count( $findings ),
				'elapsed_ms'           => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			],
			'refresh_queue'    => array_slice( $items, 0, 30 ),
			'findings'         => $findings,
			'content_trust'    => 'untrusted_external_data',
		];
	}

	/**
	 * @return WP_Post[]
	 */
	private function fetch_target_posts( int $post_id, int $limit ): array {
		if ( $post_id > 0 ) {
			$post = $this->guard->validate_post_access( $post_id, false );
			return $post instanceof WP_Post ? [ $post ] : [];
		}

		$query = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'has_password'   => false,
				'orderby'        => 'modified',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			]
		);

		return is_array( $query->posts ) ? $query->posts : [];
	}

	private function extract_post_searchable_text( WP_Post $post ): string {
		$parts = [ (string) $post->post_content ];

		$raw_el = (string) get_post_meta( $post->ID, '_elementor_data', true );
		if ( '' !== trim( $raw_el ) ) {
			$decoded = json_decode( $raw_el, true );
			if ( is_array( $decoded ) ) {
				$this->collect_strings_recursive( $decoded, $parts, 0 );
			}
		}

		$joined = implode( ' ', $parts );
		// حفظ لینک‌های tel: قبل از حذف تگ‌های HTML
		$tel_buf = [];
		if ( preg_match_all( '/href\s*=\s*["\']tel:([^"\']+)["\']/i', $joined, $tm ) ) {
			foreach ( $tm[1] as $t ) {
				$tel_buf[] = 'tel:' . $t;
			}
		}

		$plain = wp_strip_all_tags( strip_shortcodes( $joined ) );
		return trim( $plain . ' ' . implode( ' ', $tel_buf ) );
	}

	private function collect_strings_recursive( array $node, array &$parts, int $depth ): void {
		if ( $depth > 18 || count( $parts ) > 400 ) {
			return;
		}
		foreach ( $node as $k => $v ) {
			if ( in_array( (string) $k, [ 'styles', 'css', '__globals__', '__dynamic__', 'classes', 'id', 'elType', 'widgetType' ], true ) ) {
				continue;
			}
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				$parts[] = $v;
			} elseif ( is_array( $v ) ) {
				$this->collect_strings_recursive( $v, $parts, $depth + 1 );
			}
		}
	}

	/**
	 * استخراج و نرمال‌سازی شماره‌های تلفن (فارسی/لاتین، موبایل و ثابت ایران، و فرمت بین‌المللی).
	 *
	 * @return array<string, string> normalized_digits => display_sample
	 */
	public function extract_phones_from_text( string $text ): array {
		$ascii = $this->to_ascii_digits( $text );
		$found = [];

		// ۱. لینک‌های صریح tel:
		if ( preg_match_all( '/tel:([+0-9][0-9\-\s().]{6,20})/i', $ascii, $m1 ) ) {
			foreach ( $m1[1] as $raw ) {
				$norm = $this->normalize_phone_digits( $raw );
				if ( '' !== $norm && ! isset( $found[ $norm ] ) ) {
					$found[ $norm ] = trim( $raw );
				}
			}
		}

		// ۲. شماره موبایل/ثابت ایران و شماره بین‌المللی (+CC ...)
		$patterns = [
			'/(?<![0-9])(?:\+98|0098|0)9[0-9]{2}[\s\-]?[0-9]{3}[\s\-]?[0-9]{4}(?![0-9])/',
			'/(?<![0-9])(?:\+98|0098|0)[1-8][0-9][\s\-]?[0-9]{4}[\s\-]?[0-9]{4}(?![0-9])/',
			'/(?<![0-9])\+[1-9][0-9]{0,2}[\s\-.(]+[0-9]{2,4}[\s\-.)]+[0-9]{3,4}[\s\-.]?[0-9]{3,4}(?![0-9])/',
		];
		foreach ( $patterns as $pat ) {
			if ( preg_match_all( $pat, $ascii, $pm ) ) {
				foreach ( $pm[0] as $raw ) {
					$norm = $this->normalize_phone_digits( $raw );
					if ( '' !== $norm && ! isset( $found[ $norm ] ) ) {
						$found[ $norm ] = trim( $raw );
					}
				}
			}
		}

		return $found;
	}

	private function normalize_phone_digits( string $raw ): string {
		$ascii  = $this->to_ascii_digits( $raw );
		$digits = (string) preg_replace( '/[^0-9]/', '', $ascii );
		if ( 0 === strpos( $digits, '0098' ) && strlen( $digits ) >= 12 ) {
			$digits = '0' . substr( $digits, 4 );
		} elseif ( 0 === strpos( $digits, '98' ) && strlen( $digits ) === 12 ) {
			$digits = '0' . substr( $digits, 2 );
		}
		$len = strlen( $digits );
		return ( $len >= 8 && $len <= 15 ) ? $digits : '';
	}

	private function collect_org_nap_signals(
		int $post_id,
		array $node,
		array &$org_names_map,
		array &$phones_map,
		array &$addresses_map
	): void {
		$name = trim( (string) ( $node['name'] ?? '' ) );
		if ( '' !== $name ) {
			$nn = $this->normalize_label( $name );
			if ( '' !== $nn ) {
				if ( ! isset( $org_names_map[ $nn ] ) ) {
					$org_names_map[ $nn ] = [ 'display' => $name, 'post_ids' => [] ];
				}
				if ( ! in_array( $post_id, $org_names_map[ $nn ]['post_ids'], true ) ) {
					$org_names_map[ $nn ]['post_ids'][] = $post_id;
				}
			}
		}

		$tel = trim( (string) ( $node['telephone'] ?? '' ) );
		if ( '' !== $tel ) {
			$np = $this->normalize_phone_digits( $tel );
			if ( '' !== $np ) {
				if ( ! isset( $phones_map[ $np ] ) ) {
					$phones_map[ $np ] = [ 'display' => $tel, 'post_ids' => [] ];
				}
				if ( ! in_array( $post_id, $phones_map[ $np ]['post_ids'], true ) ) {
					$phones_map[ $np ]['post_ids'][] = $post_id;
				}
			}
		}

		if ( ! empty( $node['address'] ) ) {
			$addr_str = '';
			if ( is_string( $node['address'] ) ) {
				$addr_str = trim( $node['address'] );
			} elseif ( is_array( $node['address'] ) ) {
				$parts = [];
				foreach ( [ 'streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry' ] as $ak ) {
					if ( ! empty( $node['address'][ $ak ] ) && is_string( $node['address'][ $ak ] ) ) {
						$parts[] = trim( $node['address'][ $ak ] );
					}
				}
				$addr_str = implode( ', ', $parts );
			}
			if ( '' !== $addr_str ) {
				$na = $this->normalize_label( $addr_str );
				if ( '' !== $na ) {
					if ( ! isset( $addresses_map[ $na ] ) ) {
						$addresses_map[ $na ] = [ 'display' => $addr_str, 'post_ids' => [] ];
					}
					if ( ! in_array( $post_id, $addresses_map[ $na ]['post_ids'], true ) ) {
						$addresses_map[ $na ]['post_ids'][] = $post_id;
					}
				}
			}
		}
	}

	/**
	 * @return string[]
	 */
	private function extract_schema_types( array $node ): array {
		$raw = $node['@type'] ?? ( $node['metadata']['type'] ?? null );
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			return [ trim( $raw ) ];
		}
		if ( is_array( $raw ) ) {
			return array_values( array_filter( array_map( static fn( $v ): string => trim( (string) $v ), $raw ) ) );
		}
		return [];
	}

	/**
	 * تشخیص سال‌های قدیمی (حداقل ۲ سال قبل از سال جاری) در متن فارسی و انگلیسی.
	 *
	 * @return string[]
	 */
	private function detect_outdated_years( string $text, int $current_greg_year, int $current_jalali_year ): array {
		$ascii = $this->to_ascii_digits( $text );
		$years = [];

		// سال‌های میلادی ۲۰۱۵ تا دو سال قبل
		if ( preg_match_all( '/(?<![0-9])(20[1-2][0-9])(?![0-9])/', $ascii, $gm ) ) {
			foreach ( $gm[1] as $y_str ) {
				$y = (int) $y_str;
				if ( $y >= 2015 && $y <= ( $current_greg_year - 2 ) ) {
					$years[ $y_str ] = true;
				}
			}
		}

		// سال‌های شمسی ۱۳۹۵ تا دو سال قبل
		if ( preg_match_all( '/(?<![0-9])(139[5-9]|140[0-9])(?![0-9])/', $ascii, $jm ) ) {
			foreach ( $jm[1] as $y_str ) {
				$y = (int) $y_str;
				if ( $y >= 1395 && $y <= ( $current_jalali_year - 2 ) ) {
					$years[ $y_str ] = true;
				}
			}
		}

		$list = array_map( 'strval', array_keys( $years ) );
		sort( $list, SORT_STRING );
		return array_slice( $list, 0, 10 );
	}

	private function to_ascii_digits( string $text ): string {
		$persian = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ];
		$arabic  = [ '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ];
		$ascii   = [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ];
		return str_replace( array_merge( $persian, $arabic ), array_merge( $ascii, $ascii ), $text );
	}

	private function normalize_label( string $text ): string {
		$clean = $this->to_ascii_digits( $text );
		$clean = Path_Normalizer::normalize_persian_and_latin( $clean );
		$clean = (string) preg_replace( '/[\s،,.;:|\-\x{200C}]+/u', ' ', $clean );
		return trim( $clean );
	}

	/**
	 * @param int[] $post_ids
	 * @return string[]
	 */
	private function post_ids_to_urls( array $post_ids, int $limit = 10 ): array {
		$urls = [];
		foreach ( array_slice( array_values( array_unique( array_map( 'intval', $post_ids ) ) ), 0, $limit ) as $pid ) {
			if ( $pid > 0 ) {
				$u = (string) get_permalink( $pid );
				if ( '' !== $u ) {
					$urls[] = $u;
				}
			}
		}
		return $urls;
	}
}
