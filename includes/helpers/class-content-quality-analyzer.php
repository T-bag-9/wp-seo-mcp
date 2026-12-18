<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Helpers;

use WP_SEO_MCP\MCP\Finding_Formatter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Content_Quality_Analyzer {

	public const SCORE_DISCLAIMER = 'Advisory content & technical readiness score only. It reflects on-page structure, readability, and metadata completeness, and does not guarantee Google Search rankings or AI Overview inclusion.';

	/**
	 * Convert a 0..100 numeric score to a letter grade (A+ to F).
	 */
	public static function score_to_grade( int $score ): string {
		$s = max( 0, min( 100, $score ) );
		if ( $s >= 95 ) {
			return 'A+';
		}
		if ( $s >= 90 ) {
			return 'A';
		}
		if ( $s >= 85 ) {
			return 'A-';
		}
		if ( $s >= 80 ) {
			return 'B+';
		}
		if ( $s >= 75 ) {
			return 'B';
		}
		if ( $s >= 70 ) {
			return 'B-';
		}
		if ( $s >= 65 ) {
			return 'C+';
		}
		if ( $s >= 60 ) {
			return 'C';
		}
		if ( $s >= 50 ) {
			return 'D';
		}
		return 'F';
	}

	/**
	 * Detect language from text ('fa', 'en', or 'mixed').
	 */
	public static function detect_language( string $text, string $lang = 'auto' ): string {
		$norm_lang = strtolower( trim( $lang ) );
		if ( in_array( $norm_lang, [ 'fa', 'en', 'mixed' ], true ) ) {
			return $norm_lang;
		}

		$ar_count = preg_match_all( '/\p{Arabic}/u', $text );
		$en_count = preg_match_all( '/[A-Za-z]/', $text );
		$total    = (int) $ar_count + (int) $en_count;

		if ( 0 === $total ) {
			return 'en';
		}

		$ar_ratio = (int) $ar_count / $total;
		$en_ratio = (int) $en_count / $total;

		if ( $ar_ratio >= 0.15 && $en_ratio >= 0.15 ) {
			return 'mixed';
		}

		return $ar_count >= $en_count ? 'fa' : 'en';
	}

	/**
	 * Analyze rendered page audit + SEO metadata for readability, Persian/English writing quality,
	 * and 5-dimension editorial scoring (A+ to F).
	 *
	 * @param array<string, mixed> $rendered_audit
	 * @param array<string, mixed> $seo_meta
	 * @return array<string, mixed>
	 */
	public static function analyze( array $rendered_audit, array $seo_meta = [], string $lang = 'auto' ): array {
		$post_id    = (int) ( $rendered_audit['post_id'] ?? 0 );
		$url        = (string) ( $rendered_audit['url'] ?? '' );
		$plain_text = (string) ( $rendered_audit['plain_text'] ?? '' );
		$title      = self::resolve_effective_meta_value( (string) ( $seo_meta['title'] ?? '' ), (string) ( $rendered_audit['title'] ?? '' ) );
		$meta_desc  = self::resolve_effective_meta_value( (string) ( $seo_meta['description'] ?? '' ), (string) ( $rendered_audit['meta_description'] ?? '' ) );

		$sample_for_lang = trim( $plain_text . ' ' . $title . ' ' . $meta_desc );
		$detected_lang   = self::detect_language( $sample_for_lang, $lang );

		$meta_dim     = self::score_meta_quality( $rendered_audit, $seo_meta );
		$heading_dim  = self::score_heading_structure( $rendered_audit );
		$read_dim     = self::score_readability( $rendered_audit, $plain_text, $detected_lang );
		$link_dim     = self::score_internal_linking( $rendered_audit );
		$media_dim    = self::score_media_and_schema( $rendered_audit );

		$overall_score = (int) round(
			( $meta_dim['score'] * 0.20 )
			+ ( $heading_dim['score'] * 0.20 )
			+ ( $read_dim['score'] * 0.25 )
			+ ( $link_dim['score'] * 0.20 )
			+ ( $media_dim['score'] * 0.15 )
		);
		$overall_score = max( 0, min( 100, $overall_score ) );
		$overall_grade = self::score_to_grade( $overall_score );

		$dimensions = [
			'meta_quality'      => $meta_dim,
			'heading_structure' => $heading_dim,
			'readability'       => $read_dim,
			'internal_linking'  => $link_dim,
			'media_and_schema'  => $media_dim,
		];

		$findings = self::build_editorial_findings( $dimensions, $post_id, $url );

		$next_steps = [
			[
				'step'    => 1,
				'tool'    => 'inspect_editable_surfaces',
				'purpose' => 'Discover editable Gutenberg blocks, Elementor widgets, or post_core surfaces on this post.',
				'params'  => $post_id > 0 ? [ 'post_id' => $post_id ] : [],
			],
			[
				'step'    => 2,
				'tool'    => 'compile_optimization_bundle',
				'purpose' => 'Lint and stage editorial, meta, heading, and internal-link fixes atomically via lint_bundle -> stage_bundle.',
				'params'  => [ 'action' => 'lint_bundle' ],
			],
		];

		return [
			'post_id'                => $post_id,
			'url'                    => $url,
			'detected_language'      => $detected_lang,
			'overall_score'          => $overall_score,
			'overall_grade'          => $overall_grade,
			'score_disclaimer'       => self::SCORE_DISCLAIMER,
			'dimensions'             => $dimensions,
			'readability_metrics'    => $read_dim['metrics'] ?? [],
			'editorial_findings'     => $findings,
			'recommended_next_steps' => $next_steps,
		];
	}

	/**
	 * @param array<string, mixed> $rendered_audit
	 * @param array<string, mixed> $seo_meta
	 * @return array<string, mixed>
	 */
	private static function score_meta_quality( array $rendered_audit, array $seo_meta ): array {
		$score      = 100;
		$deductions = [];

		$title = self::resolve_effective_meta_value( (string) ( $seo_meta['title'] ?? '' ), (string) ( $rendered_audit['title'] ?? '' ) );
		$desc  = self::resolve_effective_meta_value( (string) ( $seo_meta['description'] ?? '' ), (string) ( $rendered_audit['meta_description'] ?? '' ) );
		$canon = trim( (string) ( $rendered_audit['canonical'] ?? '' ) );

		if ( '' === $title ) {
			$score       -= 40;
			$deductions[] = [ 'code' => 'missing_seo_title', 'points' => 40, 'detail' => 'SEO title is empty.' ];
		} else {
			$px = Path_Normalizer::estimate_serp_pixel_width( $title, 18 );
			if ( $px < 200 ) {
				$score       -= 15;
				$deductions[] = [ 'code' => 'short_seo_title', 'points' => 15, 'detail' => 'SEO title is too short for SERP visibility.' ];
			} elseif ( $px > 580 ) {
				$score       -= 15;
				$deductions[] = [ 'code' => 'truncated_seo_title', 'points' => 15, 'detail' => 'SEO title exceeds ~580px SERP display width.' ];
			}
		}

		if ( '' === $desc ) {
			$score       -= 35;
			$deductions[] = [ 'code' => 'missing_meta_description', 'points' => 35, 'detail' => 'Meta description is missing.' ];
		} else {
			$desc_len = self::utf8_strlen( $desc );
			if ( $desc_len < 70 ) {
				$score       -= 15;
				$deductions[] = [ 'code' => 'short_meta_description', 'points' => 15, 'detail' => 'Meta description is under 70 characters.' ];
			} elseif ( $desc_len > 165 ) {
				$score       -= 10;
				$deductions[] = [ 'code' => 'long_meta_description', 'points' => 10, 'detail' => 'Meta description exceeds 165 characters.' ];
			}
		}

		if ( '' === $canon ) {
			$score       -= 10;
			$deductions[] = [ 'code' => 'missing_canonical', 'points' => 10, 'detail' => 'Canonical link tag is missing.' ];
		}

		$score = max( 0, min( 100, $score ) );
		return [
			'score'      => $score,
			'grade'      => self::score_to_grade( $score ),
			'deductions' => $deductions,
			'fix_hint'   => empty( $deductions ) ? 'Meta title, description, and canonical look healthy.' : 'Refine SEO title (200-580px) and meta description (70-165 chars) via compile_optimization_bundle (seo_meta).',
		];
	}

	/**
	 * @param array<string, mixed> $rendered_audit
	 * @return array<string, mixed>
	 */
	private static function score_heading_structure( array $rendered_audit ): array {
		$score      = 100;
		$deductions = [];

		$counts = (array) ( $rendered_audit['headings']['counts'] ?? [] );
		$h1     = (int) ( $counts['h1'] ?? 0 );
		$h2     = (int) ( $counts['h2'] ?? 0 );
		$h3     = (int) ( $counts['h3'] ?? 0 );
		$words  = (int) ( $rendered_audit['word_count'] ?? 0 );

		if ( 0 === $h1 ) {
			$score       -= 35;
			$deductions[] = [ 'code' => 'missing_h1', 'points' => 35, 'detail' => 'No H1 heading found in main content.' ];
		} elseif ( $h1 > 1 ) {
			$score       -= 20;
			$deductions[] = [ 'code' => 'multiple_h1', 'points' => 20, 'detail' => sprintf( 'Found %d H1 headings; keep a single H1.', $h1 ) ];
		}

		if ( $words >= 300 && 0 === $h2 ) {
			$score       -= 25;
			$deductions[] = [ 'code' => 'missing_h2_subheadings', 'points' => 25, 'detail' => 'Content has >=300 words but no H2 subheadings.' ];
		}

		if ( $words >= 400 && ( $h2 + $h3 ) > 0 ) {
			$words_per_heading = $words / ( $h2 + $h3 );
			if ( $words_per_heading > 350 ) {
				$score       -= 15;
				$deductions[] = [ 'code' => 'low_heading_density', 'points' => 15, 'detail' => sprintf( 'Average %.0f words per subheading; break up long sections.', $words_per_heading ) ];
			}
		}

		$items = (array) ( $rendered_audit['headings']['items'] ?? [] );
		$prev  = 0;
		foreach ( $items as $item ) {
			$tag = strtolower( (string) ( $item['tag'] ?? '' ) );
			if ( preg_match( '/^h([1-6])$/', $tag, $m ) ) {
				$lvl = (int) $m[1];
				if ( $prev > 0 && $lvl > ( $prev + 1 ) ) {
					$score       -= 10;
					$deductions[] = [ 'code' => 'skipped_heading_level', 'points' => 10, 'detail' => sprintf( 'Heading hierarchy jumps from H%d to H%d.', $prev, $lvl ) ];
					break;
				}
				$prev = $lvl;
			}
		}

		$score = max( 0, min( 100, $score ) );
		return [
			'score'      => $score,
			'grade'      => self::score_to_grade( $score ),
			'deductions' => $deductions,
			'fix_hint'   => empty( $deductions ) ? 'Heading hierarchy is well-structured.' : 'Ensure a single H1 and sequential H2/H3 subheadings every 200-300 words.',
		];
	}

	/**
	 * @param array<string, mixed> $rendered_audit
	 * @return array<string, mixed>
	 */
	private static function score_readability( array $rendered_audit, string $plain_text, string $lang ): array {
		$score      = 100;
		$deductions = [];

		$word_count = (int) ( $rendered_audit['word_count'] ?? 0 );
		if ( '' !== trim( $plain_text ) ) {
			$computed_words = Main_Content_Extractor::count_words( $plain_text );
			if ( $computed_words > 0 ) {
				$word_count = $computed_words;
			}
		}

		if ( $word_count < 150 ) {
			$score       -= 30;
			$deductions[] = [ 'code' => 'thin_content', 'points' => 30, 'detail' => sprintf( 'Low word count (%d words).', $word_count ) ];
		}

		$metrics = [
			'language'             => $lang,
			'word_count'           => $word_count,
			'sentence_count'       => 0,
			'avg_sentence_words'   => 0.0,
			'long_paragraph_count' => 0,
			'flesch_reading_ease'  => null,
			'persian_issues'       => [
				'missing_zwnj_count'        => 0,
				'arabic_char_count'         => 0,
				'punctuation_spacing_count' => 0,
			],
		];

		if ( '' !== trim( $plain_text ) ) {
			// Paragraphs (wall of text check)
			$paragraphs = preg_split( '/\R+/u', trim( $plain_text ), -1, PREG_SPLIT_NO_EMPTY );
			$long_paras = 0;
			if ( is_array( $paragraphs ) ) {
				foreach ( $paragraphs as $p ) {
					if ( Main_Content_Extractor::count_words( $p ) > 120 ) {
						$long_paras++;
					}
				}
			}
			$metrics['long_paragraph_count'] = $long_paras;
			if ( $long_paras > 0 ) {
				$pts          = min( 20, $long_paras * 10 );
				$score       -= $pts;
				$deductions[] = [ 'code' => 'wall_of_text_paragraphs', 'points' => $pts, 'detail' => sprintf( '%d paragraph(s) exceed 120 words.', $long_paras ) ];
			}

			// Sentences
			$sentences      = preg_split( '/[.!?؟؛\n]+/u', trim( $plain_text ), -1, PREG_SPLIT_NO_EMPTY );
			$sentence_count = is_array( $sentences ) ? max( 1, count( $sentences ) ) : 1;
			$avg_sent_words = round( $word_count / $sentence_count, 1 );
			$metrics['sentence_count']     = $sentence_count;
			$metrics['avg_sentence_words'] = $avg_sent_words;

			if ( $avg_sent_words > 25.0 ) {
				$score       -= 15;
				$deductions[] = [ 'code' => 'long_sentences', 'points' => 15, 'detail' => sprintf( 'Average sentence length is %.1f words (target <= 25).', $avg_sent_words ) ];
			}

			// Language-specific checks
			if ( 'fa' === $lang || 'mixed' === $lang ) {
				$fa_audit    = self::audit_persian_orthography( $plain_text );
				$zwnj_hits   = (int) $fa_audit['missing_zwnj_count'];
				$arabic_hits = (int) $fa_audit['arabic_char_count'];
				$punct_hits  = (int) $fa_audit['punctuation_spacing_count'];

				$metrics['persian_issues'] = [
					'missing_zwnj_count'        => $zwnj_hits,
					'arabic_char_count'         => $arabic_hits,
					'punctuation_spacing_count' => $punct_hits,
					'kashida_count'             => (int) $fa_audit['kashida_count'],
					'mixed_digits_count'        => (int) $fa_audit['mixed_digits_count'],
					'by_rule'                   => $fa_audit['by_rule'],
				];

				if ( $zwnj_hits > 0 ) {
					$pts          = min( 15, $zwnj_hits * 3 );
					$score       -= $pts;
					$deductions[] = [ 'code' => 'persian_missing_zwnj', 'points' => $pts, 'detail' => sprintf( 'Detected %d missing Persian ZWNJ (نیم‌فاصله) occurrences.', $zwnj_hits ) ];
				}
				if ( $arabic_hits > 0 ) {
					$pts          = min( 15, $arabic_hits * 2 );
					$score       -= $pts;
					$deductions[] = [ 'code' => 'persian_arabic_characters', 'points' => $pts, 'detail' => sprintf( 'Detected %d Arabic ي/ك characters instead of Persian ی/ک.', $arabic_hits ) ];
				}
				if ( $punct_hits > 0 ) {
					$pts          = min( 10, $punct_hits * 2 );
					$score       -= $pts;
					$deductions[] = [ 'code' => 'persian_punctuation_spacing', 'points' => $pts, 'detail' => sprintf( 'Detected %d spaces before punctuation marks.', $punct_hits ) ];
				}
			}

			if ( 'en' === $lang || 'mixed' === $lang ) {
				$flesch                         = self::compute_flesch_reading_ease( $plain_text, $word_count, $sentence_count );
				$metrics['flesch_reading_ease'] = $flesch;
				if ( $flesch < 30.0 ) {
					$score       -= 20;
					$deductions[] = [ 'code' => 'english_very_low_readability', 'points' => 20, 'detail' => sprintf( 'Flesch Reading Ease is %.1f (very difficult).', $flesch ) ];
				} elseif ( $flesch < 50.0 ) {
					$score       -= 10;
					$deductions[] = [ 'code' => 'english_low_readability', 'points' => 10, 'detail' => sprintf( 'Flesch Reading Ease is %.1f (difficult; aim for >= 50).', $flesch ) ];
				}
			}
		}

		$score = max( 0, min( 100, $score ) );
		return [
			'score'      => $score,
			'grade'      => self::score_to_grade( $score ),
			'deductions' => $deductions,
			'metrics'    => $metrics,
			'fix_hint'   => empty( $deductions ) ? 'Readability and writing hygiene look clean.' : 'Shorten long sentences/paragraphs and fix Persian ZWNJ/ي/ك or English complexity.',
		];
	}

	/**
	 * Comprehensive Persian orthography audit (no mandatory ext-mbstring).
	 *
	 * @return array<string, mixed>
	 */
	public static function audit_persian_orthography( string $text, int $max_samples = 15 ): array {
		$max_samples = max( 1, min( 50, $max_samples ) );
		$samples     = [];
		$by_rule     = [
			'prefix_zwnj'         => 0,
			'plural_zwnj'         => 0,
			'comparative_zwnj'    => 0,
			'perfect_verb_zwnj'   => 0,
			'arabic_chars'        => 0,
			'kashida'             => 0,
			'punctuation_spacing' => 0,
			'mixed_digits'        => 0,
		];

		$collect = static function ( string $rule, array $matches ) use ( &$by_rule, &$samples, $max_samples ): void {
			$by_rule[ $rule ] += count( $matches );
			foreach ( $matches as $m ) {
				if ( count( $samples ) >= $max_samples ) {
					break;
				}
				$samples[] = [ 'rule' => $rule, 'match' => (string) $m ];
			}
		};

		if ( preg_match_all( '/(?<![\p{Arabic}\p{L}])(?:می|نمی)\s+\p{Arabic}+/u', $text, $m1 ) ) {
			$collect( 'prefix_zwnj', $m1[0] );
		}
		if ( preg_match_all( '/\p{Arabic}+\s+(?:ها|های|هایی|هایش|هایم|هایت)(?![\p{Arabic}\p{L}])/u', $text, $m2 ) ) {
			$collect( 'plural_zwnj', $m2[0] );
		}
		if ( preg_match_all( '/\p{Arabic}{2,}\s+(?:تر|ترین)(?![\p{Arabic}\p{L}])/u', $text, $m3 ) ) {
			$collect( 'comparative_zwnj', $m3[0] );
		}
		if ( preg_match_all( '/(?:شده|کرده|رفته|دیده|گفته|نوشته|خوانده|داشته|بوده|مرده|زده|آورده)\s+(?:است|ام|ای|اید|اند|ایم)(?![\p{Arabic}\p{L}])/u', $text, $m4 ) ) {
			$collect( 'perfect_verb_zwnj', $m4[0] );
		}
		if ( preg_match_all( '/[يك]/u', $text, $m5 ) ) {
			$collect( 'arabic_chars', $m5[0] );
		}
		if ( preg_match_all( '/ـ+/u', $text, $m6 ) ) {
			$collect( 'kashida', $m6[0] );
		}
		if ( preg_match_all( '/\s+[،؛؟!.,]/u', $text, $m7 ) ) {
			$collect( 'punctuation_spacing', $m7[0] );
		}

		$fa_digits = (int) preg_match_all( '/[۰-۹]+/u', $text );
		$en_digits = (int) preg_match_all( '/[0-9]+/', $text );
		if ( $fa_digits > 0 && $en_digits > 0 ) {
			$by_rule['mixed_digits'] = min( $fa_digits, $en_digits );
		}

		$zwnj_total = $by_rule['prefix_zwnj'] + $by_rule['plural_zwnj'] + $by_rule['comparative_zwnj'] + $by_rule['perfect_verb_zwnj'];
		$total      = $zwnj_total + $by_rule['arabic_chars'] + $by_rule['kashida'] + $by_rule['punctuation_spacing'];

		return [
			'missing_zwnj_count'        => $zwnj_total,
			'arabic_char_count'         => $by_rule['arabic_chars'],
			'punctuation_spacing_count' => $by_rule['punctuation_spacing'],
			'kashida_count'             => $by_rule['kashida'],
			'mixed_digits_count'        => $by_rule['mixed_digits'],
			'total_issues'              => $total,
			'by_rule'                   => $by_rule,
			'samples'                   => $samples,
		];
	}

	/**
	 * Lossless HTML-aware Persian orthography auto-fix proposal.
	 * Never modifies inside HTML tags/attributes, <code>, <pre>, <script>, <style>, URLs, or [shortcodes].
	 *
	 * @return array<string, mixed>
	 */
	public static function propose_persian_orthography_fixes( string $html ): array {
		$tokens          = preg_split( '/(<(?:code|pre|script|style)\b[^>]*>.*?<\/(?:code|pre|script|style)>|<[^>]+>|\[[^\[\]]+\]|https?:\/\/[^\s<>"\']+)/isu', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$changes_by_rule = [
			'prefix_zwnj'         => 0,
			'plural_zwnj'         => 0,
			'comparative_zwnj'    => 0,
			'perfect_verb_zwnj'   => 0,
			'arabic_chars'        => 0,
			'kashida'             => 0,
			'punctuation_spacing' => 0,
		];

		if ( ! is_array( $tokens ) ) {
			return [
				'fixed_html'      => $html,
				'changes_count'   => 0,
				'changes_by_rule' => $changes_by_rule,
				'changed'         => false,
			];
		}

		$zwnj = "\u{200C}";
		foreach ( $tokens as $idx => $seg ) {
			if ( 0 !== $idx % 2 || '' === $seg ) {
				continue;
			}
			$c = 0;

			$seg = (string) preg_replace( '/[ي]/u', 'ی', $seg, -1, $c1 );
			$seg = (string) preg_replace( '/[ك]/u', 'ک', $seg, -1, $c2 );
			$changes_by_rule['arabic_chars'] += $c1 + $c2;

			$seg = (string) preg_replace( '/ـ+/u', '', $seg, -1, $c );
			$changes_by_rule['kashida'] += $c;

			$seg = (string) preg_replace( '/(?<![\p{Arabic}\p{L}])(می|نمی)\s+(\p{Arabic}+)/u', '$1' . $zwnj . '$2', $seg, -1, $c );
			$changes_by_rule['prefix_zwnj'] += $c;

			$seg = (string) preg_replace( '/(\p{Arabic}+)\s+(ها|های|هایی|هایش|هایم|هایت)(?![\p{Arabic}\p{L}])/u', '$1' . $zwnj . '$2', $seg, -1, $c );
			$changes_by_rule['plural_zwnj'] += $c;

			$seg = (string) preg_replace( '/(\p{Arabic}{2,})\s+(تر|ترین)(?![\p{Arabic}\p{L}])/u', '$1' . $zwnj . '$2', $seg, -1, $c );
			$changes_by_rule['comparative_zwnj'] += $c;

			$seg = (string) preg_replace( '/(شده|کرده|رفته|دیده|گفته|نوشته|خوانده|داشته|بوده|مرده|زده|آورده)\s+(است|ام|ای|اید|اند|ایم)(?![\p{Arabic}\p{L}])/u', '$1' . $zwnj . '$2', $seg, -1, $c );
			$changes_by_rule['perfect_verb_zwnj'] += $c;

			$seg = (string) preg_replace( '/\s+([،؛؟!])/u', '$1', $seg, -1, $c );
			$changes_by_rule['punctuation_spacing'] += $c;

			$tokens[ $idx ] = $seg;
		}

		$fixed_html    = implode( '', $tokens );
		$changes_count = array_sum( $changes_by_rule );

		return [
			'fixed_html'      => $fixed_html,
			'changes_count'   => $changes_count,
			'changes_by_rule' => $changes_by_rule,
			'changed'         => $fixed_html !== $html,
		];
	}

	/**
	 * @param array<string, mixed> $rendered_audit
	 * @return array<string, mixed>
	 */
	private static function score_internal_linking( array $rendered_audit ): array {
		$score      = 100;
		$deductions = [];

		$internal = (int) ( $rendered_audit['links']['internal_count'] ?? 0 );
		$words    = (int) ( $rendered_audit['word_count'] ?? 0 );

		if ( 0 === $internal ) {
			$score       -= 40;
			$deductions[] = [ 'code' => 'no_internal_links', 'points' => 40, 'detail' => 'No internal links found in main content.' ];
		} elseif ( $words >= 500 && $internal < 2 ) {
			$score       -= 20;
			$deductions[] = [ 'code' => 'few_internal_links', 'points' => 20, 'detail' => 'Long content (>=500 words) has fewer than 2 internal links.' ];
		}

		$score = max( 0, min( 100, $score ) );
		return [
			'score'      => $score,
			'grade'      => self::score_to_grade( $score ),
			'deductions' => $deductions,
			'fix_hint'   => empty( $deductions ) ? 'Internal linking coverage is adequate.' : 'Add contextual internal links via manage_internal_links or compile_optimization_bundle.',
		];
	}

	/**
	 * @param array<string, mixed> $rendered_audit
	 * @return array<string, mixed>
	 */
	private static function score_media_and_schema( array $rendered_audit ): array {
		$score      = 100;
		$deductions = [];

		$total_imgs  = (int) ( $rendered_audit['images']['total_images'] ?? $rendered_audit['images']['total'] ?? 0 );
		$missing_alt = (int) ( $rendered_audit['images']['missing_alt_count'] ?? 0 );
		$json_ld     = (array) ( $rendered_audit['json_ld']['types'] ?? [] );

		if ( $total_imgs > 0 && $missing_alt > 0 ) {
			$pts          = min( 40, $missing_alt * 15 );
			$score       -= $pts;
			$deductions[] = [ 'code' => 'images_missing_alt', 'points' => $pts, 'detail' => sprintf( '%d image(s) missing alt text.', $missing_alt ) ];
		}

		if ( empty( $json_ld ) ) {
			$score       -= 25;
			$deductions[] = [ 'code' => 'missing_json_ld_schema', 'points' => 25, 'detail' => 'No JSON-LD structured data detected on rendered page.' ];
		}

		$score = max( 0, min( 100, $score ) );
		return [
			'score'      => $score,
			'grade'      => self::score_to_grade( $score ),
			'deductions' => $deductions,
			'fix_hint'   => empty( $deductions ) ? 'Media alt text and JSON-LD schema are present.' : 'Add descriptive alt attributes (media_meta) and JSON-LD schema (schema_patch).',
		];
	}

	private static function resolve_effective_meta_value( string $seo_val, string $rendered_val ): string {
		$trimmed_seo = trim( $seo_val );
		if ( '' !== $trimmed_seo && ! preg_match( '/%[a-zA-Z0-9_\-]+%|%%[a-zA-Z0-9_\-]+%%|#(?:post_title|site_title|separator_sa)/', $trimmed_seo ) ) {
			return $trimmed_seo;
		}
		return trim( $rendered_val );
	}

	private static function utf8_strlen( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text, 'UTF-8' );
		}
		$count = preg_match_all( '/./us', $text );
		return false !== $count ? (int) $count : strlen( $text );
	}

	private static function compute_flesch_reading_ease( string $text, int $word_count, int $sentence_count ): float {
		if ( $word_count <= 0 || $sentence_count <= 0 ) {
			return 0.0;
		}
		preg_match_all( '/[A-Za-z]+/', $text, $matches );
		$en_words = $matches[0] ?? [];
		if ( empty( $en_words ) ) {
			return 100.0;
		}

		$syllables = 0;
		foreach ( $en_words as $w ) {
			$syllables += self::count_english_syllables( $w );
		}

		$en_word_count = count( $en_words );
		$asl           = $word_count / $sentence_count;
		$asw           = $syllables / max( 1, $en_word_count );
		$raw           = 206.835 - ( 1.015 * $asl ) - ( 84.6 * $asw );

		return round( max( 0.0, min( 100.0, $raw ) ), 1 );
	}

	private static function count_english_syllables( string $word ): int {
		$w = strtolower( trim( $word ) );
		if ( strlen( $w ) <= 3 ) {
			return 1;
		}
		$w = (string) preg_replace( '/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $w );
		$w = (string) preg_replace( '/^y/', '', $w );
		preg_match_all( '/[aeiouy]{1,2}/', $w, $m );
		$count = count( $m[0] ?? [] );
		return max( 1, $count );
	}

	/**
	 * @param array<string, array<string, mixed>> $dimensions
	 * @return array<int, array<string, mixed>>
	 */
	private static function build_editorial_findings( array $dimensions, int $post_id, string $url ): array {
		$findings = [];
		$urls     = '' !== $url ? [ $url ] : [];
		$idx      = 1;

		foreach ( $dimensions as $dim_key => $dim ) {
			foreach ( (array) ( $dim['deductions'] ?? [] ) as $ded ) {
				$pts      = (int) ( $ded['points'] ?? 10 );
				$severity = $pts >= 30 ? 'high' : ( $pts >= 15 ? 'medium' : 'low' );
				$code     = (string) ( $ded['code'] ?? 'editorial_issue' );

				$findings[] = Finding_Formatter::make(
					sprintf( 'cq-%d-%d-%s', $post_id, $idx++, $code ),
					$code,
					$severity,
					0.85,
					$urls,
					[
						'dimension' => $dim_key,
						'points'    => $pts,
						'detail'    => (string) ( $ded['detail'] ?? '' ),
					],
					[
						'tool'    => 'compile_optimization_bundle',
						'summary' => (string) ( $dim['fix_hint'] ?? '' ),
						'params'  => $post_id > 0 ? [ 'post_id' => $post_id ] : [],
					],
					true
				);
			}
		}

		return $findings;
	}
}
