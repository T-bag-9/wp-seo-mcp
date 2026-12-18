<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Helpers;

use WP_SEO_MCP\Integrations\Content_Indexer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persian & Multilingual Search Intelligence + 4-Component Explainable Opportunity Scorer (Wave A).
 *
 * Pure, zero-HTTP computation designed to run in < 50ms on shared hosting.
 */
class Keyword_Intelligence_Scorer {

	/** @var array<string, string> Colloquial/variant Persian tokens -> canonical form */
	private const PERSIAN_COLLOQUIAL_MAP = [
		'چجوری'  => 'چگونه',
		'چطور'   => 'چگونه',
		'چطوری'  => 'چگونه',
		'میخوام' => 'میخواهم',
		'میخوای' => 'میخواهی',
		'واسه'   => 'برای',
		'چنده'   => 'قیمت',
		'چندتومن'=> 'قیمت',
		'قسطی'   => 'اقساطی',
		'اموزش'  => 'آموزش',
		'انلاین' => 'آنلاین',
		'ارزون'  => 'ارزان',
		'ایفون'  => 'آیفون',
		'لپتاپ'  => 'لپ تاپ',
	];

	/** @var array<string, string> Bilingual Persian/English equivalence map for clustering & mapping */
	private const BILINGUAL_SYNONYMS = [
		'سئو'        => 'seo',
		'وردپرس'     => 'wordpress',
		'ووکامرس'    => 'woocommerce',
		'المنتور'    => 'elementor',
		'گوگل'       => 'google',
		'اینستاگرام' => 'instagram',
		'آیفون'      => 'iphone',
		'ایفون'      => 'iphone',
		'سامسونگ'    => 'samsung',
		'لپتاپ'      => 'laptop',
		'موبایل'     => 'mobile',
		'گرامر'      => 'grammar',
		'انگلیسی'    => 'english',
		'هاست'       => 'hosting',
		'دامنه'      => 'domain',
		'پلاگین'     => 'plugin',
		'افزونه'     => 'plugin',
		'قالب'       => 'theme',
		'کش'         => 'cache',
		'ردیس'       => 'redis',
		'اسکیما'     => 'schema',
	];

	/** @var string[] Major Iranian cities / local intent markers */
	private const IRANIAN_LOCATIONS = [
		'تهران', 'مشهد', 'اصفهان', 'شیراز', 'تبریز', 'کرج', 'اهواز', 'قم',
		'کرمانشاه', 'ارومیه', 'رشت', 'زاهدان', 'همدان', 'کرمان', 'یزد',
		'اردبیل', 'بندرعباس', 'قزوین', 'زنجان', 'سنندج', 'گرگان', 'ساری',
		'مشگین شهر', 'کیش', 'بوشهر', 'ایران',
	];

	/** @var string[] Persian suffixes stripped safely during lightweight stemming */
	private const PERSIAN_SUFFIXES = [ 'ترین', 'های', 'ها', 'تر', 'ان' ];

	/** @var string[] UGC / Forum domains indicating weak editorial resistance */
	private const UGC_DOMAINS = [
		'ninisite.com', 'virgool.io', 'aparat.com', 'reddit.com',
		'quora.com', 'stackexchange.com', 'stackoverflow.com', 'medium.com', 'youtube.com',
	];

	/** @var string[] Marketplace / E-commerce aggregator domains */
	private const MARKETPLACE_DOMAINS = [
		'digikala.com', 'torob.com', 'emalls.ir', 'basalam.com', 'amazon.com', 'ebay.com',
	];

	/**
	 * Full Persian/Multilingual keyword analysis preserving raw vs normalized vs canonical forms.
	 *
	 * @return array{
	 *   raw_keyword: string,
	 *   normalized_keyword: string,
	 *   canonical_keyword: string,
	 *   language: string,
	 *   normalization_rules: string[],
	 *   tokens: string[],
	 *   canonical_tokens: string[],
	 *   local_intent: array{is_local: bool, locations: string[]}
	 * }
	 */
	public static function analyze_keyword( string $raw ): array {
		$raw_trim = trim( $raw );
		$rules    = [];

		$norm = Path_Normalizer::normalize_persian_and_latin( $raw_trim );
		if ( $norm !== self::utf8_lower( $raw_trim ) ) {
			$rules[] = 'persian_latin_fold';
		}

		if ( false !== strpos( $norm, "\u{200C}" ) || false !== strpos( $norm, "\u{200B}" ) ) {
			$rules[] = 'zwnj_space_fold';
		}
		$norm = str_replace( [ "\u{200C}", "\u{200B}" ], ' ', $norm );
		$norm = (string) preg_replace( '/\s+/u', ' ', $norm );
		$norm = trim( $norm );

		$lang = preg_match( '/\p{Arabic}/u', $norm ) ? 'fa' : 'en';

		$raw_parts = '' !== $norm ? preg_split( '/\s+/u', $norm, -1, PREG_SPLIT_NO_EMPTY ) : [];
		$raw_parts = is_array( $raw_parts ) ? $raw_parts : [];

		$synonyms = self::get_bilingual_synonyms();
		$canon    = [];

		foreach ( $raw_parts as $tok ) {
			$t = $tok;
			if ( isset( self::PERSIAN_COLLOQUIAL_MAP[ $t ] ) ) {
				$t       = self::PERSIAN_COLLOQUIAL_MAP[ $t ];
				$rules[] = 'colloquial_fold';
			}

			// Handle multi-word expansion (e.g. لپتاپ -> لپ تاپ).
			$sub_tokens = preg_split( '/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY );
			$sub_tokens = is_array( $sub_tokens ) ? $sub_tokens : [ $t ];

			foreach ( $sub_tokens as $st ) {
				$stemmed = 'fa' === $lang ? self::stem_persian_token( $st ) : $st;
				if ( $stemmed !== $st ) {
					$rules[] = 'persian_stem';
				}
				if ( isset( $synonyms[ $stemmed ] ) ) {
					$stemmed = $synonyms[ $stemmed ];
					$rules[] = 'bilingual_synonym';
				} elseif ( isset( $synonyms[ $st ] ) ) {
					$stemmed = $synonyms[ $st ];
					$rules[] = 'bilingual_synonym';
				}
				if ( '' !== $stemmed ) {
					$canon[] = $stemmed;
				}
			}
		}

		$canonical_keyword = implode( ' ', $canon );
		$base_tokens       = self::extract_base_tokens( $norm );
		$canonical_tokens  = self::extract_base_tokens( $canonical_keyword );
		if ( empty( $canonical_tokens ) ) {
			$canonical_tokens = array_values( array_unique( $canon ) );
		}

		return [
			'raw_keyword'         => $raw_trim,
			'normalized_keyword'  => $norm,
			'canonical_keyword'   => $canonical_keyword,
			'language'            => $lang,
			'normalization_rules' => array_values( array_unique( $rules ) ),
			'tokens'              => $base_tokens,
			'canonical_tokens'    => $canonical_tokens,
			'local_intent'        => self::detect_local_intent( $norm ),
		];
	}

	/**
	 * Lightweight Persian stemmer: strips common plural/comparative suffixes safely.
	 */
	public static function stem_persian_token( string $token ): string {
		$chars = self::utf8_chars( $token );
		$len   = count( $chars );
		if ( $len < 5 ) {
			return $token;
		}
		foreach ( self::PERSIAN_SUFFIXES as $suffix ) {
			$s_chars = self::utf8_chars( $suffix );
			$s_len   = count( $s_chars );
			if ( $len - $s_len >= 3 && array_slice( $chars, -$s_len ) === $s_chars ) {
				return implode( '', array_slice( $chars, 0, $len - $s_len ) );
			}
		}
		return $token;
	}

	/**
	 * Hybrid similarity combining Token Jaccard and Character 3-gram Jaccard.
	 * Preserves exact token similarity while catching Persian spacing/typo variants.
	 *
	 * @param string[] $tokens_a
	 * @param string[] $tokens_b
	 */
	public static function hybrid_similarity( array $tokens_a, string $canon_a, array $tokens_b, string $canon_b ): float {
		$tok_sim  = self::jaccard_set( $tokens_a, $tokens_b );
		$gram_sim = self::jaccard_set( self::char_trigrams( $canon_a ), self::char_trigrams( $canon_b ) );

		// Blend token + 3-gram similarity, never scoring lower than pure token Jaccard when tokens match strongly.
		$blended = ( 0.65 * $tok_sim ) + ( 0.35 * $gram_sim );
		return max( $tok_sim, $blended );
	}

	/**
	 * Separate Funnel Stage classifier (independent from Search Intent).
	 */
	public static function classify_funnel_stage( string $query, string $intent ): string {
		$q = trim( $query );
		if ( '' === $q ) {
			return 'tofu';
		}

		// Strong BOFU purchase / booking / pricing signals.
		if ( preg_match( '/\b(buy|order|purchase|coupon|discount|checkout|hire|book|pricing|price|quote|demo|trial)\b|(?:خرید|سفارش|اقساطی|قسطی|فروش|تخفیف|تعرفه|ثبت نام|رزرو|نمایندگی|قیمت\s+روز)/iu', $q ) ) {
			return 'bofu';
		}

		// MOFU evaluation / comparison / consideration signals.
		if ( preg_match( '/\b(best|top|vs|versus|review|reviews|compare|comparison|alternative|pros|cons|worth|pricing|cost)\b|(?:بهترین|مقایسه|بررسی|نظرات|تفاوت|فرق|جایگزین|مزایا|معایب|تجربه\s+خرید|قیمت|هزینه|ارزش\s+دارد)/iu', $q ) ) {
			return 'mofu';
		}

		if ( 'transactional' === $intent ) {
			return 'bofu';
		}
		if ( 'commercial' === $intent ) {
			return 'mofu';
		}

		return 'tofu';
	}

	/**
	 * Predict expected SERP page type so clusters do not mix mismatched page formats.
	 */
	public static function classify_expected_page_type( string $query, string $intent, bool $is_local = false ): string {
		$q = trim( $query );
		if ( $is_local ) {
			return 'local_service';
		}
		if ( preg_match( '/\b(vs|versus|compare|comparison|best|top|alternative|review|reviews)\b|(?:بهترین|مقایسه|تفاوت|فرق|جایگزین|بررسی|مزایا)/iu', $q ) ) {
			return 'comparison';
		}
		if ( preg_match( '/\b(price|pricing|cost|quote|tariff|fee)\b|(?:قیمت|تعرفه|هزینه)/iu', $q ) ) {
			if ( preg_match( '/(?:طراحی|سئو|آموزش|کلاس|دوره|خدمات|تعمیر|مشاوره)|\b(service|agency|course|class|repair|consulting)\b/iu', $q ) ) {
				return 'service_pricing';
			}
			return 'product';
		}
		if ( 'transactional' === $intent ) {
			if ( preg_match( '/(?:انواع|لیست|مدل|فروشگاه|دسته)|\b(category|catalog|models|types|list)\b/iu', $q ) ) {
				return 'category';
			}
			return 'product';
		}
		if ( 'navigational' === $intent ) {
			return 'landing';
		}
		return 'guide';
	}

	/**
	 * Detect Iranian/English local intent signals.
	 *
	 * @return array{is_local: bool, locations: string[]}
	 */
	public static function detect_local_intent( string $normalized ): array {
		$locations = [];
		foreach ( self::IRANIAN_LOCATIONS as $city ) {
			if ( false !== strpos( $normalized, $city ) ) {
				$locations[] = $city;
			}
		}

		$has_cue = (bool) preg_match( '/\b(near\s+me|local|in\s+[a-z]{3,})\b|(?:نزدیک\s*ترین|نزدیکترین|نمایندگی\s+در|حضوری\s+در)/iu', $normalized );

		return [
			'is_local'  => ! empty( $locations ) || $has_cue,
			'locations' => array_values( array_unique( $locations ) ),
		];
	}

	/**
	 * Resolve canonical 4-state Keyword-to-Page mapping status.
	 *
	 * @param array<int, array<string, mixed>> $matched_posts
	 * @param array<string, mixed>             $gsc_metrics
	 */
	public static function resolve_mapping_status(
		string $base_action,
		string $recommended_action,
		array $matched_posts,
		array $gsc_metrics,
		bool $is_targeted = false
	): string {
		$gsc_split = count( (array) ( $gsc_metrics['post_ids'] ?? [] ) ) >= 2
			|| count( (array) ( $gsc_metrics['urls'] ?? [] ) ) >= 2;

		if ( 'resolve_cannibalization' === $base_action || 'resolve_cannibalization' === $recommended_action || $gsc_split ) {
			return 'cannibalized';
		}

		$has_gsc  = ! empty( $gsc_metrics['available'] ) && (int) ( $gsc_metrics['impressions'] ?? 0 ) > 0;
		$has_page = ! empty( $matched_posts ) || ! empty( $gsc_metrics['post_ids'] ) || ! empty( $gsc_metrics['urls'] );

		if ( ! $has_page || 'create_new_page' === $recommended_action ) {
			return 'uncovered';
		}

		if ( 'optimize_meta' === $recommended_action ) {
			return 'underperforming';
		}

		if ( $has_gsc ) {
			$pos = $gsc_metrics['position'] ?? null;
			$ctr = (float) ( $gsc_metrics['ctr_percent'] ?? 0.0 );
			if ( null !== $pos && $pos >= 4.0 && $pos <= 20.0 && ( $ctr < 3.0 || ! $is_targeted ) ) {
				return 'underperforming';
			}
		}

		return 'underoptimized';
	}

	/**
	 * Compute 4-component explainable Opportunity Score (0..100) + independent Confidence level.
	 *
	 * Formula:
	 * - Demand Evidence : 0..25
	 * - Business Value  : 0..25
	 * - Content Gap     : 0..20
	 * - Rankability     : 0..30
	 *
	 * @param array<string, mixed> $signals
	 * @return array{
	 *   opportunity_score: int,
	 *   score_breakdown: array{demand_evidence: int, business_value: int, content_gap: int, rankability: int},
	 *   confidence: string,
	 *   evidence: string[],
	 *   serp_content_resistance: ?int
	 * }
	 */
	public static function score_opportunity( array $signals ): array {
		$impressions     = isset( $signals['impressions'] ) && null !== $signals['impressions'] ? (int) $signals['impressions'] : null;
		$ctr_percent     = isset( $signals['ctr_percent'] ) && null !== $signals['ctr_percent'] ? (float) $signals['ctr_percent'] : null;
		$expected_ctr    = isset( $signals['expected_ctr'] ) && null !== $signals['expected_ctr'] ? (float) $signals['expected_ctr'] : null;
		$position        = isset( $signals['position'] ) && null !== $signals['position'] ? (float) $signals['position'] : null;
		$gsc_available   = ! empty( $signals['gsc_available'] ) && null !== $impressions && $impressions > 0;
		$intent          = (string) ( $signals['intent'] ?? 'informational' );
		$funnel_stage    = (string) ( $signals['funnel_stage'] ?? 'tofu' );
		$mapping_status  = (string) ( $signals['mapping_status'] ?? 'uncovered' );
		$missing_title   = ! empty( $signals['missing_in_title'] );
		$missing_h1      = ! empty( $signals['missing_in_h1'] );
		$has_woo_match   = ! empty( $signals['has_woo_match'] );
		$intent_mismatch = ! empty( $signals['intent_mismatch'] );
		$cluster_size    = max( 1, (int) ( $signals['cluster_size'] ?? 1 ) );
		$source_count    = max( 0, (int) ( $signals['source_count'] ?? 0 ) );
		$has_serp        = ! empty( $signals['has_serp'] );

		$evidence = [];

		// 1. Demand Evidence (0..25)
		$demand = 0.0;
		if ( $gsc_available ) {
			$gsc_pts = min( 15.0, log10( max( 10, $impressions ) ) * 4.5 );
			$demand += $gsc_pts;
			$evidence[] = sprintf( '%s GSC impressions (pos %s)', number_format( $impressions ), null !== $position ? (string) $position : 'n/a' );

			if ( null !== $ctr_percent && null !== $expected_ctr && $expected_ctr > $ctr_percent ) {
				$gap_pts = min( 5.0, ( $expected_ctr - $ctr_percent ) * 1.2 );
				$demand += $gap_pts;
				$evidence[] = sprintf( 'CTR %.2f%% is below site baseline %.2f%%', $ctr_percent, $expected_ctr );
			}
		} elseif ( null !== $impressions && $impressions > 0 ) {
			// Supplied volume/impression proxy.
			$demand += min( 14.0, log10( max( 10, $impressions ) ) * 3.8 );
			$evidence[] = sprintf( 'External demand proxy: %s', number_format( $impressions ) );
		} else {
			// Exploratory signal from cluster size / multi-source suggest confirmation.
			$demand += min( 8.0, 2.0 + ( $cluster_size * 1.2 ) + ( $source_count * 1.5 ) );
			if ( $source_count >= 2 ) {
				$evidence[] = sprintf( 'Confirmed across %d discovery sources', $source_count );
			}
		}
		if ( $cluster_size >= 3 ) {
			$demand += min( 5.0, ( $cluster_size - 2 ) * 1.0 );
		}
		$demand = (int) max( 0, min( 25, round( $demand ) ) );

		// 2. Business Value (0..25)
		$business = 'bofu' === $funnel_stage ? 15.0 : ( 'mofu' === $funnel_stage ? 11.0 : 5.0 );
		if ( 'transactional' === $intent ) {
			$business += 4.0;
		} elseif ( 'commercial' === $intent ) {
			$business += 2.0;
		}
		if ( $has_woo_match ) {
			$business += 6.0;
			$evidence[] = 'Matches active WooCommerce product/category inventory';
		}
		if ( $intent_mismatch ) {
			$business += 2.0;
			$evidence[] = 'Commercial intent mismatch: blog page ranks while store inventory exists';
		}
		$business = (int) max( 0, min( 25, round( $business ) ) );

		// 3. Content Gap (0..20)
		$gap = 8.0;
		if ( 'uncovered' === $mapping_status ) {
			$gap        = 17.0;
			$evidence[] = 'No dedicated target page covers this topic yet';
		} elseif ( 'cannibalized' === $mapping_status ) {
			$gap        = 15.0;
			$evidence[] = 'Multiple URLs compete for this cluster (cannibalization)';
		} elseif ( 'underperforming' === $mapping_status ) {
			$gap = 12.0;
		} else {
			$gap = 9.0;
		}
		if ( $missing_title ) {
			$gap       += 5.0;
			$evidence[] = 'Target keyword missing from page Title';
		}
		if ( $missing_h1 ) {
			$gap       += 3.0;
			$evidence[] = 'Target keyword missing from page H1';
		}
		$gap = (int) max( 0, min( 20, round( $gap ) ) );

		// 4. Rankability (0..30)
		$rankability = 14.0;
		if ( $gsc_available && null !== $position ) {
			if ( $position >= 4.0 && $position <= 15.0 ) {
				$rankability = 28.0;
				$evidence[]  = 'Strike-distance ranking (positions 4-15) offers fast uplift';
			} elseif ( $position > 15.0 && $position <= 25.0 ) {
				$rankability = 22.0;
				$evidence[]  = 'Page-2 ranking (positions 16-25) with clear topical footprint';
			} elseif ( $position < 4.0 ) {
				$rankability = 18.0;
			} else {
				$rankability = 12.0;
			}
		} elseif ( 'underoptimized' === $mapping_status ) {
			$rankability = 18.0;
		} elseif ( 'cannibalized' === $mapping_status ) {
			$rankability = 16.0;
		}
		$rankability = (int) max( 0, min( 30, round( $rankability ) ) );

		$total = (int) max( 1, min( 100, $demand + $business + $gap + $rankability ) );

		// Independent Confidence Level (never conflate exploratory score with high-confidence GSC/SERP evidence).
		if ( $gsc_available && ( $has_serp || $has_woo_match || $impressions >= 100 ) ) {
			$confidence = 'high';
		} elseif ( $gsc_available || $has_serp || ( null !== $impressions && $impressions > 0 ) ) {
			$confidence = 'medium';
		} elseif ( $cluster_size >= 2 || $source_count >= 1 ) {
			$confidence = 'low';
		} else {
			$confidence = 'insufficient';
		}

		return [
			'opportunity_score'       => $total,
			'score_breakdown'         => [
				'demand_evidence' => $demand,
				'business_value'  => $business,
				'content_gap'     => $gap,
				'rankability'     => $rankability,
			],
			'confidence'              => $confidence,
			'evidence'                => array_values( array_unique( $evidence ) ),
			'serp_content_resistance' => null, // Strictly null until real SERP data is supplied (Wave C).
		];
	}

	/**
	 * Build site-specific CTR baseline by position bucket from raw GSC rows.
	 *
	 * @param array<int, array<string, mixed>> $raw_rows
	 * @return array<string, array{ctr_percent: float, samples: int}>
	 */
	public static function compute_site_ctr_baseline( array $raw_rows ): array {
		$buckets = [];
		foreach ( $raw_rows as $row ) {
			if ( ! isset( $row['position'] ) || ! is_numeric( $row['position'] ) ) {
				continue;
			}
			$imp = (int) ( $row['impressions'] ?? 0 );
			if ( $imp <= 0 ) {
				continue;
			}
			$b = self::position_bucket( (float) $row['position'] );
			if ( ! isset( $buckets[ $b ] ) ) {
				$buckets[ $b ] = [ 'impressions' => 0, 'clicks' => 0, 'samples' => 0 ];
			}
			$buckets[ $b ]['impressions'] += $imp;
			$buckets[ $b ]['clicks']      += (int) ( $row['clicks'] ?? 0 );
			$buckets[ $b ]['samples']++;
		}

		$out = [];
		foreach ( $buckets as $b => $data ) {
			$out[ $b ] = [
				'ctr_percent' => $data['impressions'] > 0 ? round( ( $data['clicks'] / $data['impressions'] ) * 100, 2 ) : 0.0,
				'samples'     => $data['samples'],
			];
		}

		return $out;
	}

	/**
	 * Expected CTR for a position, preferring site baseline when >= 3 samples exist.
	 *
	 * @param array<string, array{ctr_percent: float, samples: int}> $site_baseline
	 */
	public static function expected_ctr_for_position( float $position, array $site_baseline = [] ): float {
		$bucket = self::position_bucket( $position );
		if ( isset( $site_baseline[ $bucket ] ) && (int) ( $site_baseline[ $bucket ]['samples'] ?? 0 ) >= 3 ) {
			return (float) $site_baseline[ $bucket ]['ctr_percent'];
		}

		// Conservative organic fallback curve when site has insufficient bucket samples.
		$fallback = [
			'1-3'   => 14.0,
			'4-5'   => 6.5,
			'6-10'  => 3.5,
			'11-15' => 1.8,
			'16-20' => 1.0,
			'21+'   => 0.5,
		];
		return $fallback[ $bucket ] ?? 1.5;
	}

	private static function position_bucket( float $position ): string {
		if ( $position <= 3.5 ) {
			return '1-3';
		}
		if ( $position <= 5.5 ) {
			return '4-5';
		}
		if ( $position <= 10.5 ) {
			return '6-10';
		}
		if ( $position <= 15.5 ) {
			return '11-15';
		}
		if ( $position <= 20.5 ) {
			return '16-20';
		}
		return '21+';
	}

	/**
	 * @return array<string, string>
	 */
	private static function get_bilingual_synonyms(): array {
		$map = self::BILINGUAL_SYNONYMS;
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wp_seo_mcp_keyword_synonyms', $map );
			if ( is_array( $filtered ) ) {
				$map = $filtered;
			}
		}
		return $map;
	}

	/**
	 * @return string[]
	 */
	private static function extract_base_tokens( string $text ): array {
		if ( '' === $text ) {
			return [];
		}
		if ( class_exists( Content_Indexer::class ) ) {
			$freqs = Content_Indexer::tokenize_frequencies( $text, 30 );
			if ( ! empty( $freqs ) ) {
				return array_keys( $freqs );
			}
		}
		$parts = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? array_values( array_unique( $parts ) ) : [];
	}

	/**
	 * @return string[]
	 */
	private static function char_trigrams( string $text ): array {
		$clean = (string) preg_replace( '/\s+/u', '', trim( $text ) );
		$chars = self::utf8_chars( $clean );
		$len   = count( $chars );
		if ( $len < 3 ) {
			return '' !== $clean ? [ $clean ] : [];
		}
		$grams = [];
		for ( $i = 0; $i <= $len - 3; $i++ ) {
			$grams[] = $chars[ $i ] . $chars[ $i + 1 ] . $chars[ $i + 2 ];
		}
		return array_values( array_unique( $grams ) );
	}

	/**
	 * Safe UTF-8 character splitter that works with or without ext-mbstring.
	 *
	 * @return string[]
	 */
	private static function utf8_chars( string $text ): array {
		if ( '' === $text ) {
			return [];
		}
		$parts = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? $parts : str_split( $text );
	}

	/**
	 * Wave C: Analyze real SERP results to compute explainable serp_content_resistance (0..100).
	 * Strictly returns serp_content_resistance => null when organic_results are absent.
	 *
	 * @param array<string, mixed> $serp_data
	 * @return array{
	 *   serp_content_resistance: ?int,
	 *   difficulty_band: ?string,
	 *   title_match_ratio: float,
	 *   root_domain_ratio: float,
	 *   ugc_weak_spots: array<int, array<string, mixed>>,
	 *   marketplace_domains: array<int, array<string, mixed>>,
	 *   serp_signals: string[]
	 * }
	 */
	public static function analyze_serp_resistance( string $keyword, array $serp_data ): array {
		$organic = [];
		if ( ! empty( $serp_data['organic_results'] ) && is_array( $serp_data['organic_results'] ) ) {
			$organic = $serp_data['organic_results'];
		} elseif ( ! empty( $serp_data['top_results'] ) && is_array( $serp_data['top_results'] ) ) {
			$organic = $serp_data['top_results'];
		}

		if ( empty( $organic ) ) {
			return [
				'serp_content_resistance' => null,
				'difficulty_band'         => null,
				'title_match_ratio'       => 0.0,
				'root_domain_ratio'       => 0.0,
				'ugc_weak_spots'          => [],
				'marketplace_domains'     => [],
				'serp_signals'            => [],
			];
		}

		$top10      = array_slice( $organic, 0, 10 );
		$top5       = array_slice( $top10, 0, 5 );
		$top5_count = max( 1, count( $top5 ) );

		$kw_analysis = self::analyze_keyword( $keyword );
		$kw_canon    = $kw_analysis['canonical_keyword'];
		$kw_tokens   = $kw_analysis['canonical_tokens'];

		$title_matches       = 0;
		$root_domains        = 0;
		$ugc_weak_spots      = [];
		$marketplace_domains = [];

		foreach ( $top5 as $idx => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$pos   = isset( $item['position'] ) ? (int) $item['position'] : ( isset( $item['rank'] ) ? (int) $item['rank'] : ( $idx + 1 ) );
			$title = trim( (string) ( $item['title'] ?? '' ) );
			$link  = trim( (string) ( $item['link'] ?? $item['url'] ?? '' ) );

			$domain = strtolower( trim( (string) ( $item['domain'] ?? '' ) ) );
			if ( '' === $domain && '' !== $link ) {
				$domain = strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) );
			}
			if ( str_starts_with( $domain, 'www.' ) ) {
				$domain = substr( $domain, 4 );
			}

			if ( '' !== $title && '' !== $kw_canon ) {
				$t_an = self::analyze_keyword( $title );
				if ( false !== strpos( $t_an['canonical_keyword'], $kw_canon ) ) {
					$title_matches++;
				} elseif ( ! empty( $kw_tokens ) ) {
					$hit = count( array_intersect( $kw_tokens, $t_an['canonical_tokens'] ) );
					if ( ( $hit / count( $kw_tokens ) ) >= 0.7 ) {
						$title_matches++;
					}
				}
			}

			$is_root = false;
			if ( array_key_exists( 'is_root_domain', $item ) ) {
				$is_root = (bool) $item['is_root_domain'];
			} elseif ( '' !== $link ) {
				$path    = (string) wp_parse_url( $link, PHP_URL_PATH );
				$is_root = ( '' === $path || '/' === $path );
			}
			if ( $is_root ) {
				$root_domains++;
			}

			if ( '' !== $domain ) {
				if ( self::matches_domain_list( $domain, self::UGC_DOMAINS ) ) {
					$ugc_weak_spots[] = [
						'position' => $pos,
						'domain'   => $domain,
						'title'    => $title,
						'link'     => $link,
					];
				}
				if ( self::matches_domain_list( $domain, self::MARKETPLACE_DOMAINS ) ) {
					$marketplace_domains[] = [
						'position' => $pos,
						'domain'   => $domain,
						'title'    => $title,
						'link'     => $link,
					];
				}
			}
		}

		$title_match_ratio = round( $title_matches / $top5_count, 2 );
		$root_domain_ratio = round( $root_domains / $top5_count, 2 );

		$resistance = 45.0
			+ ( $title_match_ratio * 25.0 )
			+ ( $root_domain_ratio * 20.0 )
			- min( 30.0, count( $ugc_weak_spots ) * 12.0 )
			+ min( 15.0, count( $marketplace_domains ) * 6.0 );

		$resistance_int  = (int) max( 0, min( 100, round( $resistance ) ) );
		$difficulty_band = $resistance_int <= 35 ? 'easy' : ( $resistance_int <= 65 ? 'moderate' : 'hard' );

		$signals = [
			sprintf( 'Top-5 exact/canonical title match ratio: %d%%', (int) round( $title_match_ratio * 100 ) ),
			sprintf( 'Top-5 root-domain ratio: %d%%', (int) round( $root_domain_ratio * 100 ) ),
		];
		if ( ! empty( $ugc_weak_spots ) ) {
			$ugc_list  = array_values( array_unique( array_map( static fn( array $u ): string => (string) $u['domain'], $ugc_weak_spots ) ) );
			$signals[] = 'UGC/forum weak spots in top 5: ' . implode( ', ', $ugc_list );
		}
		if ( ! empty( $marketplace_domains ) ) {
			$mkt_list  = array_values( array_unique( array_map( static fn( array $m ): string => (string) $m['domain'], $marketplace_domains ) ) );
			$signals[] = 'Marketplace/e-commerce domains in top 5: ' . implode( ', ', $mkt_list );
		}

		return [
			'serp_content_resistance' => $resistance_int,
			'difficulty_band'         => $difficulty_band,
			'title_match_ratio'       => $title_match_ratio,
			'root_domain_ratio'       => $root_domain_ratio,
			'ugc_weak_spots'          => $ugc_weak_spots,
			'marketplace_domains'     => $marketplace_domains,
			'serp_signals'            => $signals,
		];
	}

	/**
	 * @param string[] $domain_list
	 */
	private static function matches_domain_list( string $domain, array $domain_list ): bool {
		foreach ( $domain_list as $target ) {
			if ( $domain === $target || str_ends_with( $domain, '.' . $target ) ) {
				return true;
			}
		}
		return false;
	}

	private static function utf8_lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * @param string[] $a
	 * @param string[] $b
	 */
	private static function jaccard_set( array $a, array $b ): float {
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}
		$inter = count( array_intersect( $a, $b ) );
		if ( 0 === $inter ) {
			return 0.0;
		}
		$union = count( array_unique( array_merge( $a, $b ) ) );
		return $union > 0 ? ( $inter / $union ) : 0.0;
	}
}
