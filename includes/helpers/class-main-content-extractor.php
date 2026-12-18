<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Main_Content_Extractor {

	/**
	 * استخراج ساختاریافته محتوای اصلی یا کل صفحه با حذف نویز هدر/منو/فوتر.
	 *
	 * @param string $html       HTML خام یا رندرشده.
	 * @param string $scope      'main' (پیش‌فرض کم‌نویز) یا 'full'.
	 * @param int    $max_links  سقف نمونه لینک‌های بازگشتی برای صرفه‌جویی توکن.
	 * @param int    $max_images سقف نمونه تصاویر فاقد ALT.
	 * @return array<string, mixed>
	 */
	public static function extract(
		string $html,
		string $scope = 'main',
		int $max_links = 25,
		int $max_images = 15
	): array {
		$scope = ( 'full' === $scope ) ? 'full' : 'main';

		if ( '' === trim( $html ) ) {
			return self::empty_result( $scope, 'empty' );
		}

		if ( ! class_exists( '\DOMDocument' ) || ! class_exists( '\DOMXPath' ) ) {
			return self::extract_fallback_regex( $html, $scope, $max_links, $max_images );
		}

		$prev_errors = libxml_use_internal_errors( true );

		try {
			$dom         = new \DOMDocument( '1.0', 'UTF-8' );
			$is_full_doc = (bool) preg_match( '/<(?:!doctype|html|body)\b/i', $html );

			if ( $is_full_doc ) {
				$trimmed_start = ltrim( $html );
				$wrapped       = ( 0 === stripos( $trimmed_start, '<?xml' ) )
					? $html
					: '<?xml encoding="UTF-8">' . $html;
			} else {
				$wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
					. $html
					. '</body></html>';
			}

			$flags = defined( 'LIBXML_NONET' ) ? LIBXML_NONET : 0;
			if ( defined( 'LIBXML_NOERROR' ) ) {
				$flags |= LIBXML_NOERROR;
			}
			if ( defined( 'LIBXML_NOWARNING' ) ) {
				$flags |= LIBXML_NOWARNING;
			}

			$dom->loadHTML( $wrapped, $flags );
			$xpath = new \DOMXPath( $dom );

			$container_matched = 'body';
			$root_node         = null;

			if ( 'main' === $scope ) {
				$selectors = [
					'main'          => '//main',
					'role=main'     => '//*[@role="main"]',
					'article'       => '//article',
					'entry-content' => '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
					'elementor'     => '//*[contains(concat(" ", normalize-space(@class), " "), " elementor-location-single ")]',
				];

				foreach ( $selectors as $label => $expr ) {
					$nodes = $xpath->query( $expr );
					if ( $nodes && $nodes->length > 0 ) {
						$root_node         = $nodes->item( 0 );
						$container_matched = $label;
						break;
					}
				}
			}

			if ( null === $root_node ) {
				$body_nodes = $xpath->query( '//body' );
				$root_node  = ( $body_nodes && $body_nodes->length > 0 ) ? $body_nodes->item( 0 ) : $dom->documentElement;
			}

			if ( null === $root_node ) {
				return self::empty_result( $scope, 'none' );
			}

			// حذف تگ‌های نویز (از جمله head/title در صورت نبود body؛ و در حالت main، هدر/منو/فوتر/سایدبار).
			$noise_tags = [ 'head', 'title', 'script', 'style', 'noscript', 'template', 'svg', 'iframe' ];
			if ( 'main' === $scope ) {
				$noise_tags = array_merge( $noise_tags, [ 'header', 'nav', 'footer', 'aside' ] );
			}

			self::strip_noise_nodes( $xpath, $root_node, $noise_tags, 'main' === $scope );

			// استخراج تیترها (H1 تا H6 با شمارنده واقعی جدا از سقف نمونه و ترتیب DOM)
			$headings         = [
				'h1' => [],
				'h2' => [],
				'h3' => [],
				'h4' => [],
				'h5' => [],
				'h6' => [],
			];
			$heading_counts   = [
				'h1' => 0,
				'h2' => 0,
				'h3' => 0,
				'h4' => 0,
				'h5' => 0,
				'h6' => 0,
			];
			$ordered_headings = [];
			$h_nodes          = $xpath->query( './/h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $root_node );
			if ( $h_nodes ) {
				foreach ( $h_nodes as $node ) {
					$tag  = strtolower( $node->nodeName );
					$text = self::clean_text( $node->textContent );
					if ( '' !== $text && isset( $headings[ $tag ] ) ) {
						++$heading_counts[ $tag ];
						$truncated = Path_Normalizer::utf8_substr( $text, 140 );
						if ( count( $headings[ $tag ] ) < 20 ) {
							$headings[ $tag ][] = $truncated;
						}
						if ( count( $ordered_headings ) < 60 ) {
							$ordered_headings[] = [
								'tag'  => $tag,
								'text' => $truncated,
							];
						}
					}
				}
			}

			// شمارش کلمات (سازگار با فارسی و لاتین)
			$plain_text = self::clean_text( $root_node->textContent );
			$word_count = self::count_words( $plain_text );

			// استخراج لینک‌ها
			$internal_count     = 0;
			$external_count     = 0;
			$empty_anchor_count = 0;
			$nofollow_count     = 0;
			$internal_samples   = [];
			$external_samples   = [];
			$seen_internal      = [];

			$a_nodes = $xpath->query( './/a[@href]', $root_node );
			if ( $a_nodes ) {
				foreach ( $a_nodes as $a ) {
					/** @var \DOMElement $a */
					$href = trim( (string) $a->getAttribute( 'href' ) );
					if ( '' === $href || 0 === strpos( $href, '#' ) || 0 === strpos( strtolower( $href ), 'javascript:' ) || 0 === strpos( strtolower( $href ), 'mailto:' ) || 0 === strpos( strtolower( $href ), 'tel:' ) ) {
						continue;
					}

					$anchor = self::clean_text( $a->textContent );
					$rel    = strtolower( (string) $a->getAttribute( 'rel' ) );

					if ( '' === $anchor ) {
						$img_alt = '';
						$img_in  = $xpath->query( './/img[@alt]', $a );
						if ( $img_in && $img_in->length > 0 ) {
							$img_alt = self::clean_text( (string) $img_in->item( 0 )->getAttribute( 'alt' ) );
						}
						if ( '' === $img_alt ) {
							++$empty_anchor_count;
						}
					}

					if ( false !== strpos( $rel, 'nofollow' ) ) {
						++$nofollow_count;
					}

					if ( Path_Normalizer::is_same_site_internal_url( $href ) ) {
						++$internal_count;
						$norm = Path_Normalizer::normalize_path( $href );
						if ( ! isset( $seen_internal[ $norm ] ) && count( $internal_samples ) < $max_links ) {
							$seen_internal[ $norm ] = true;
							$internal_samples[]     = [
								'path'   => $norm,
								'anchor' => Path_Normalizer::utf8_substr( $anchor, 80 ),
								'rel'    => trim( $rel ),
							];
						}
					} else {
						++$external_count;
						if ( count( $external_samples ) < min( 15, $max_links ) ) {
							$external_samples[] = [
								'url'    => Path_Normalizer::utf8_substr( $href, 160 ),
								'anchor' => Path_Normalizer::utf8_substr( $anchor, 80 ),
							];
						}
					}
				}
			}

			// استخراج تصاویر
			$img_total           = 0;
			$missing_alt_count   = 0;
			$missing_alt_samples = [];

			$img_nodes = $xpath->query( './/img', $root_node );
			if ( $img_nodes ) {
				foreach ( $img_nodes as $img ) {
					/** @var \DOMElement $img */
					++$img_total;
					$alt = trim( (string) $img->getAttribute( 'alt' ) );
					if ( '' === $alt ) {
						++$missing_alt_count;
						if ( count( $missing_alt_samples ) < $max_images ) {
							$src = trim( (string) $img->getAttribute( 'src' ) );
							if ( '' === $src ) {
								$src = trim( (string) $img->getAttribute( 'data-src' ) );
							}
							$missing_alt_samples[] = Path_Normalizer::utf8_substr( $src, 160 );
						}
					}
				}
			}

			return [
				'scope'             => $scope,
				'container_matched' => $container_matched,
				'word_count'        => $word_count,
				'headings'          => [
					'h1_count' => $heading_counts['h1'],
					'h2_count' => $heading_counts['h2'],
					'h3_count' => $heading_counts['h3'],
					'h4_count' => $heading_counts['h4'],
					'h5_count' => $heading_counts['h5'],
					'h6_count' => $heading_counts['h6'],
					'h1'       => $headings['h1'],
					'h2'       => $headings['h2'],
					'h3'       => $headings['h3'],
					'h4'       => $headings['h4'],
					'h5'       => $headings['h5'],
					'h6'       => $headings['h6'],
					'ordered'  => $ordered_headings,
				],
				'links'             => [
					'internal_count'     => $internal_count,
					'external_count'     => $external_count,
					'empty_anchor_count' => $empty_anchor_count,
					'nofollow_count'     => $nofollow_count,
					'internal_samples'   => $internal_samples,
					'external_samples'   => $external_samples,
				],
				'images'            => [
					'total'               => $img_total,
					'missing_alt_count'   => $missing_alt_count,
					'missing_alt_samples' => $missing_alt_samples,
				],
			];
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_errors );
		}
	}

	private static function strip_noise_nodes( \DOMXPath $xpath, \DOMNode $root, array $tags, bool $strip_landmark_roles ): void {
		$queries = [];
		foreach ( $tags as $tag ) {
			$queries[] = './/' . $tag;
		}
		if ( $strip_landmark_roles ) {
			$queries[] = './/*[@role="navigation" or @role="banner" or @role="contentinfo" or @role="complementary"]';
		}

		$nodes = $xpath->query( implode( ' | ', $queries ), $root );
		if ( ! $nodes ) {
			return;
		}

		$to_remove = [];
		foreach ( $nodes as $node ) {
			if ( $node !== $root ) {
				$to_remove[] = $node;
			}
		}

		foreach ( $to_remove as $node ) {
			if ( null !== $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
	}

	private static function clean_text( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return trim( $text );
	}

	public static function count_words( string $text ): int {
		$clean = trim( $text );
		if ( '' === $clean ) {
			return 0;
		}
		$parts = preg_split( '/[\s\p{P}\p{Z}]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? count( $parts ) : 0;
	}

	private static function empty_result( string $scope, string $matched ): array {
		return [
			'scope'             => $scope,
			'container_matched' => $matched,
			'word_count'        => 0,
			'headings'          => [
				'h1_count' => 0,
				'h2_count' => 0,
				'h3_count' => 0,
				'h4_count' => 0,
				'h5_count' => 0,
				'h6_count' => 0,
				'h1'       => [],
				'h2'       => [],
				'h3'       => [],
				'h4'       => [],
				'h5'       => [],
				'h6'       => [],
				'ordered'  => [],
			],
			'links'             => [
				'internal_count'     => 0,
				'external_count'     => 0,
				'empty_anchor_count' => 0,
				'nofollow_count'     => 0,
				'internal_samples'   => [],
				'external_samples'   => [],
			],
			'images'            => [
				'total'               => 0,
				'missing_alt_count'   => 0,
				'missing_alt_samples' => [],
			],
		];
	}

	private static function extract_fallback_regex( string $html, string $scope, int $max_links, int $max_images ): array {
		$clean = (string) preg_replace( '#<(head|title|script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', $html );
		if ( 'main' === $scope ) {
			$clean = (string) preg_replace( '#<(header|nav|footer|aside)\b[^>]*>.*?</\1>#is', ' ', $clean );
		}

		$text              = self::clean_text( wp_strip_all_tags( $clean ) );
		$res               = self::empty_result( $scope, 'regex_fallback' );
		$res['word_count'] = self::count_words( $text );

		if ( preg_match_all( '#<(h[1-6])\b[^>]*>(.*?)</\1>#is', $clean, $hm, PREG_SET_ORDER ) ) {
			foreach ( $hm as $row ) {
				$tag = strtolower( $row[1] );
				$val = self::clean_text( wp_strip_all_tags( $row[2] ) );
				if ( '' !== $val && isset( $res['headings'][ $tag ] ) ) {
					++$res['headings'][ $tag . '_count' ];
					$truncated = Path_Normalizer::utf8_substr( $val, 140 );
					if ( count( $res['headings'][ $tag ] ) < 20 ) {
						$res['headings'][ $tag ][] = $truncated;
					}
					if ( count( $res['headings']['ordered'] ) < 60 ) {
						$res['headings']['ordered'][] = [
							'tag'  => $tag,
							'text' => $truncated,
						];
					}
				}
			}
		}

		if ( preg_match_all( '#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $clean, $am, PREG_SET_ORDER ) ) {
			foreach ( $am as $row ) {
				$href   = trim( $row[1] );
				$anchor = self::clean_text( wp_strip_all_tags( $row[2] ) );
				if ( '' === $href || 0 === strpos( $href, '#' ) ) {
					continue;
				}
				if ( Path_Normalizer::is_same_site_internal_url( $href ) ) {
					++$res['links']['internal_count'];
					if ( count( $res['links']['internal_samples'] ) < $max_links ) {
						$res['links']['internal_samples'][] = [
							'path'   => Path_Normalizer::normalize_path( $href ),
							'anchor' => Path_Normalizer::utf8_substr( $anchor, 80 ),
							'rel'    => '',
						];
					}
				} else {
					++$res['links']['external_count'];
				}
			}
		}

		if ( preg_match_all( '#<img\b[^>]*>#is', $clean, $im ) ) {
			$res['images']['total'] = count( $im[0] );
			foreach ( $im[0] as $tag ) {
				if ( ! preg_match( '/\balt=["\']([^"\']+)["\']/i', $tag ) ) {
					++$res['images']['missing_alt_count'];
					if ( count( $res['images']['missing_alt_samples'] ) < $max_images && preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $tag, $sm ) ) {
						$res['images']['missing_alt_samples'][] = Path_Normalizer::utf8_substr( $sm[1], 160 );
					}
				}
			}
		}

		return $res;
	}

	/**
	 * تبدیل HTML به Markdown تمیز (بدون نویز هدر/منو/فوتر) با سقف امن بایت و سازگار با UTF-8 فارسی.
	 */
	public static function to_markdown( string $html, string $scope = 'main', int $max_bytes = 65536 ): string {
		$scope     = ( 'full' === $scope ) ? 'full' : 'main';
		$max_bytes = max( 512, min( 262144, $max_bytes ) );

		if ( '' === trim( $html ) ) {
			return '';
		}

		if ( ! class_exists( '\DOMDocument' ) || ! class_exists( '\DOMXPath' ) ) {
			$clean = (string) preg_replace( '#<(head|title|script|style|noscript|svg|iframe)\b[^>]*>.*?</\1>#is', ' ', $html );
			if ( 'main' === $scope ) {
				$clean = (string) preg_replace( '#<(header|nav|footer|aside)\b[^>]*>.*?</\1>#is', ' ', $clean );
			}
			$text = self::clean_text( wp_strip_all_tags( $clean ) );
			return self::trim_utf8_bytes( $text, $max_bytes );
		}

		$prev_errors = libxml_use_internal_errors( true );

		try {
			$dom         = new \DOMDocument( '1.0', 'UTF-8' );
			$is_full_doc = (bool) preg_match( '/<(?:!doctype|html|body)\b/i', $html );

			if ( $is_full_doc ) {
				$trimmed_start = ltrim( $html );
				$wrapped       = ( 0 === stripos( $trimmed_start, '<?xml' ) )
					? $html
					: '<?xml encoding="UTF-8">' . $html;
			} else {
				$wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
					. $html
					. '</body></html>';
			}

			$flags = defined( 'LIBXML_NONET' ) ? LIBXML_NONET : 0;
			if ( defined( 'LIBXML_NOERROR' ) ) {
				$flags |= LIBXML_NOERROR;
			}
			if ( defined( 'LIBXML_NOWARNING' ) ) {
				$flags |= LIBXML_NOWARNING;
			}

			$dom->loadHTML( $wrapped, $flags );
			$xpath     = new \DOMXPath( $dom );
			$root_node = self::resolve_root_node( $dom, $xpath, $scope );
			if ( null === $root_node ) {
				return '';
			}

			$noise_tags = [ 'head', 'title', 'script', 'style', 'noscript', 'template', 'svg', 'iframe' ];
			if ( 'main' === $scope ) {
				$noise_tags = array_merge( $noise_tags, [ 'header', 'nav', 'footer', 'aside' ] );
			}
			self::strip_noise_nodes( $xpath, $root_node, $noise_tags, 'main' === $scope );

			$md = self::render_node_to_markdown( $root_node );
			$md = (string) preg_replace( "/[ \t]+\n/u", "\n", $md );
			$md = (string) preg_replace( "/\n{3,}/u", "\n\n", $md );
			$md = trim( $md );

			return self::trim_utf8_bytes( $md, $max_bytes );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_errors );
		}
	}

	/**
	 * ممیزی مبتنی بر شواهد شفافیت محتوا و آمادگی استناد AI (Advisory Citation-Readiness Auditor):
	 * ارزیابی ساختار معنایی (هدینگ‌ها، لیست‌ها، جداول، آکاردئون‌ها)، شفافیت پاسخ، یکپارچگی اسکیما،
	 * شواهد و تازگی محتوا، و دسترسی‌پذیری فنی — با تفکیک زیرامتیازهای مستند (نه فرمول رسمی رتبه‌بندی).
	 *
	 * @param string[]             $json_ld_types
	 * @param array<string, mixed> $context       Optional metadata: post_modified_gmt, post_date_gmt, is_noindex, meta_robots, images_total, images_missing_alt, internal_links_count, external_links_count.
	 * @return array<string, mixed>
	 */
	public static function analyze_citation_readiness( string $html, array $json_ld_types = [], string $scope = 'main', array $context = [] ): array {
		$scope = ( 'full' === $scope ) ? 'full' : 'main';

		$h1_count                 = 0;
		$word_count               = 0;
		$tables_count             = 0;
		$lists_count              = 0;
		$list_items_count         = 0;
		$details_count            = 0;
		$dl_count                 = 0;
		$blockquote_count         = 0;
		$question_headings        = [];
		$direct_answers           = [];
		$near_direct_answers      = 0;
		$total_headings_evaluated = 0;
		$has_numeric_evidence     = false;
		$external_citations_count = 0;
		$internal_links_count     = 0;
		$images_total             = 0;
		$images_missing_alt       = 0;
		$html_time_iso            = '';

		$normalized_schema = array_values(
			array_unique(
				array_filter(
					array_map( static fn( $t ): string => trim( (string) $t ), $json_ld_types ),
					static fn( string $t ): bool => '' !== $t
				)
			)
		);

		if ( '' !== trim( $html ) && class_exists( '\DOMDocument' ) && class_exists( '\DOMXPath' ) ) {
			$prev_errors = libxml_use_internal_errors( true );

			try {
				$dom         = new \DOMDocument( '1.0', 'UTF-8' );
				$is_full_doc = (bool) preg_match( '/<(?:!doctype|html|body)\b/i', $html );
				$wrapped     = $is_full_doc
					? ( 0 === stripos( ltrim( $html ), '<?xml' ) ? $html : '<?xml encoding="UTF-8">' . $html )
					: '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>';

				$flags = defined( 'LIBXML_NONET' ) ? LIBXML_NONET : 0;
				if ( defined( 'LIBXML_NOERROR' ) ) {
					$flags |= LIBXML_NOERROR;
				}
				if ( defined( 'LIBXML_NOWARNING' ) ) {
					$flags |= LIBXML_NOWARNING;
				}

				$dom->loadHTML( $wrapped, $flags );
				$xpath     = new \DOMXPath( $dom );
				$root_node = self::resolve_root_node( $dom, $xpath, $scope );

				if ( null !== $root_node ) {
					$noise_tags = [ 'head', 'title', 'script', 'style', 'noscript', 'template', 'svg', 'iframe' ];
					if ( 'main' === $scope ) {
						$noise_tags = array_merge( $noise_tags, [ 'header', 'nav', 'footer', 'aside' ] );
					}
					self::strip_noise_nodes( $xpath, $root_node, $noise_tags, 'main' === $scope );

					// شمارش H1 و کلمات اصلی.
					$h1_nodes = $xpath->query( './/h1', $root_node );
					$h1_count = $h1_nodes ? $h1_nodes->length : 0;

					$plain_text = self::clean_text( $root_node->textContent );
					$word_count = self::count_words( $plain_text );

					// شواهد عددی/آماری (ارقام لاتین یا فارسی همراه با بافت متنی، درصد، واحد یا سال).
					$has_numeric_evidence = (bool) preg_match( '/(?:[0-9۰-۹]{1,4}\s*(?:%|٪|سال|ماه|روز|ساعت|دقیقه|کلمه|سطح|جلسه|نفر|تومان|دلار|ms|kb|mb|px)|(?:19|20|13|14)[0-9]{2}|[۱][۳۴][۰-۹]{2}|[0-9۰-۹]+\s*(?:تا|الی|-|–)\s*[0-9۰-۹]+)/u', $plain_text );

					// ۱. جداول HTML واقعی (حداقل ۲ ردیف).
					$t_nodes = $xpath->query( './/table', $root_node );
					if ( $t_nodes ) {
						foreach ( $t_nodes as $tbl ) {
							$rows = $xpath->query( './/tr', $tbl );
							if ( $rows && $rows->length >= 2 ) {
								++$tables_count;
							}
						}
					}
					if ( $tables_count > 0 ) {
						$has_numeric_evidence = true;
					}

					// ۲. لیست‌های ساختاریافته (ul/ol با حداقل ۲ آیتم)، لیست تعاریف (dl) و آکاردئون‌های نیتیو (<details>).
					$l_nodes = $xpath->query( './/ul | .//ol', $root_node );
					if ( $l_nodes ) {
						foreach ( $l_nodes as $lst ) {
							$lis = $xpath->query( './li', $lst );
							if ( $lis && $lis->length >= 2 ) {
								++$lists_count;
								$list_items_count += $lis->length;
							}
						}
					}

					$dl_nodes = $xpath->query( './/dl', $root_node );
					if ( $dl_nodes ) {
						foreach ( $dl_nodes as $dl ) {
							$dts = $xpath->query( './dt', $dl );
							if ( $dts && $dts->length >= 2 ) {
								++$dl_count;
							}
						}
					}

					$det_nodes = $xpath->query( './/details', $root_node );
					if ( $det_nodes ) {
						foreach ( $det_nodes as $det ) {
							$sum = $xpath->query( './summary', $det );
							if ( $sum && $sum->length >= 1 ) {
								++$details_count;
							}
						}
					}

					$bq_nodes         = $xpath->query( './/blockquote | .//cite', $root_node );
					$blockquote_count = $bq_nodes ? $bq_nodes->length : 0;

					// ۳. لینک‌های استنادی/داخلی و تصاویر و تگ <time>.
					$site_host = function_exists( 'home_url' )
						? strtolower( (string) wp_parse_url( (string) home_url( '/' ), PHP_URL_HOST ) )
						: '';
					$a_nodes = $xpath->query( './/a[@href]', $root_node );
					if ( $a_nodes ) {
						foreach ( $a_nodes as $a_node ) {
							if ( ! $a_node instanceof \DOMElement ) {
								continue;
							}
							$href = trim( (string) $a_node->getAttribute( 'href' ) );
							if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) || 0 === stripos( $href, 'javascript:' ) ) {
								continue;
							}
							$host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
							if ( '' === $host || ( '' !== $site_host && $host === $site_host ) ) {
								++$internal_links_count;
							} else {
								++$external_citations_count;
							}
						}
					}

					$img_nodes = $xpath->query( './/img', $root_node );
					if ( $img_nodes ) {
						foreach ( $img_nodes as $img_node ) {
							if ( ! $img_node instanceof \DOMElement ) {
								continue;
							}
							++$images_total;
							if ( '' === trim( (string) $img_node->getAttribute( 'alt' ) ) ) {
								++$images_missing_alt;
							}
						}
					}

					$time_nodes = $xpath->query( './/time[@datetime]', $root_node );
					if ( $time_nodes && $time_nodes->length > 0 ) {
						$first_time = $time_nodes->item( 0 );
						if ( $first_time instanceof \DOMElement ) {
							$html_time_iso = trim( (string) $first_time->getAttribute( 'datetime' ) );
						}
					}

					// ۴. هدینگ‌های سوالی + پاسخ‌های مستقیم ۴۰ تا ۶۰ کلمه‌ای بلافاصله پس از هدینگ.
					$h_nodes = $xpath->query( './/h2 | .//h3', $root_node );
					if ( $h_nodes ) {
						foreach ( $h_nodes as $h_node ) {
							$h_text = self::clean_text( $h_node->textContent );
							if ( '' === $h_text ) {
								continue;
							}
							++$total_headings_evaluated;

							if ( self::is_question_heading( $h_text ) && count( $question_headings ) < 15 ) {
								$question_headings[] = Path_Normalizer::utf8_substr( $h_text, 120 );
							}

							$next_p = self::find_next_paragraph_after_heading( $h_node );
							if ( '' !== $next_p ) {
								$wc = self::count_words( $next_p );
								if ( $wc >= 40 && $wc <= 60 ) {
									if ( count( $direct_answers ) < 10 ) {
										$direct_answers[] = [
											'heading'    => Path_Normalizer::utf8_substr( $h_text, 100 ),
											'word_count' => $wc,
											'excerpt'    => Path_Normalizer::utf8_substr( $next_p, 140 ),
										];
									}
								} elseif ( $wc >= 30 && $wc <= 75 ) {
									++$near_direct_answers;
								}
							}
						}
					}
				}
			} finally {
				libxml_clear_errors();
				libxml_use_internal_errors( $prev_errors );
			}
		}

		// تکمیل سیگنال‌ها از متادیتای اختیاری کانتکست (بدون جایگزینی غیرمجاز داده‌های واقعی).
		if ( isset( $context['images_total'] ) && is_numeric( $context['images_total'] ) ) {
			$images_total = max( $images_total, (int) $context['images_total'] );
		}
		if ( isset( $context['images_missing_alt'] ) && is_numeric( $context['images_missing_alt'] ) ) {
			$images_missing_alt = max( $images_missing_alt, (int) $context['images_missing_alt'] );
		}
		if ( isset( $context['internal_links_count'] ) && is_numeric( $context['internal_links_count'] ) ) {
			$internal_links_count = max( $internal_links_count, (int) $context['internal_links_count'] );
		}
		if ( isset( $context['external_links_count'] ) && is_numeric( $context['external_links_count'] ) ) {
			$external_citations_count = max( $external_citations_count, (int) $context['external_links_count'] );
		}

		$is_noindex = ! empty( $context['is_noindex'] );
		if ( ! $is_noindex && ! empty( $context['meta_robots'] ) && is_string( $context['meta_robots'] ) ) {
			$is_noindex = false !== stripos( $context['meta_robots'], 'noindex' );
		}

		$freshness_days   = null;
		$freshness_status = 'unknown';
		$ref_date_raw     = '';
		if ( ! empty( $context['post_modified_gmt'] ) && is_string( $context['post_modified_gmt'] ) ) {
			$ref_date_raw = trim( $context['post_modified_gmt'] );
		} elseif ( ! empty( $context['post_date_gmt'] ) && is_string( $context['post_date_gmt'] ) ) {
			$ref_date_raw = trim( $context['post_date_gmt'] );
		} elseif ( '' !== $html_time_iso ) {
			$ref_date_raw = $html_time_iso;
		}
		if ( '' !== $ref_date_raw && '0000-00-00 00:00:00' !== $ref_date_raw ) {
			$ts = strtotime( $ref_date_raw . ( false === strpos( $ref_date_raw, 'T' ) && false === strpos( $ref_date_raw, 'Z' ) && false === strpos( $ref_date_raw, '+' ) ? ' UTC' : '' ) );
			if ( false !== $ts ) {
				$now_ts         = isset( $context['now_timestamp'] ) && is_numeric( $context['now_timestamp'] ) ? (int) $context['now_timestamp'] : time();
				$freshness_days = max( 0, (int) floor( ( $now_ts - $ts ) / 86400 ) );
				if ( $freshness_days <= 180 ) {
					$freshness_status = 'fresh';
				} elseif ( $freshness_days <= 365 ) {
					$freshness_status = 'aging';
				} else {
					$freshness_status = 'stale';
				}
			}
		}

		// ۵. پوشش Schema با ارزش بالا برای لنگرسازی موجودیت و بافت معنایی.
		$high_value_types   = [ 'FAQPage', 'HowTo', 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'Product', 'Course', 'Dataset', 'Person', 'Organization', 'EducationalOrganization', 'LocalBusiness', 'AboutPage' ];
		$matched_high_value = array_values( array_intersect( $normalized_schema, $high_value_types ) );
		$has_schema         = ! empty( $normalized_schema );

		// =========================================================================
		// زیرامتیازهای شفاف و مبتنی بر شواهد (جمع ۱۰۰ امتیاز، صرفاً مشاوره‌ای)
		// =========================================================================

		// الف) ساختار معنایی (۰ تا ۲۵): بدون جریمه مصنوعی بابت نبود <table> در صورت استفاده از لیست/آکاردئون.
		$q_count       = count( $question_headings );
		$q_pts         = $q_count >= 2 ? 12 : ( 1 === $q_count ? 7 : ( $total_headings_evaluated >= 3 ? 4 : 0 ) );
		$has_rich_blks = ( $tables_count >= 1 || $lists_count >= 2 || ( $lists_count >= 1 && $details_count >= 2 ) || $dl_count >= 1 );
		$blk_pts       = $has_rich_blks ? 13 : ( ( $lists_count >= 1 || $details_count >= 2 ) ? 9 : ( 1 === $details_count ? 5 : 0 ) );
		$score_semantic = min( 25, $q_pts + $blk_pts );
		$ev_semantic    = [
			sprintf( '%d question-intent heading(s) out of %d H2/H3 evaluated', $q_count, $total_headings_evaluated ),
			sprintf( '%d list(s), %d table(s), %d native <details> accordion(s), %d definition list(s)', $lists_count, $tables_count, $details_count, $dl_count ),
		];

		// ب) شفافیت و مستقیمی پاسخ‌ها (۰ تا ۲۵).
		$da_count      = count( $direct_answers );
		$score_clarity = $da_count >= 2
			? 25
			: ( 1 === $da_count
				? min( 25, 18 + ( ( $near_direct_answers >= 1 || $details_count >= 2 ) ? 5 : 0 ) )
				: ( $near_direct_answers >= 1 ? 10 : ( $details_count >= 2 ? 8 : 0 ) ) );
		$ev_clarity = [
			sprintf( '%d direct 40-60 word answer paragraph(s) immediately following headings', $da_count ),
			sprintf( '%d near-direct (30-75 word) answer paragraph(s)', $near_direct_answers ),
		];

		// ج) یکپارچگی موجودیت و اسکیما (۰ تا ۲۰).
		$hv_count     = count( $matched_high_value );
		$score_entity = $hv_count >= 2 ? 20 : ( 1 === $hv_count ? 18 : ( $has_schema ? 10 : 0 ) );
		$ev_entity    = ! empty( $matched_high_value )
			? [ 'Entity-anchoring JSON-LD types detected: ' . implode( ', ', $matched_high_value ) ]
			: ( $has_schema ? [ 'Generic JSON-LD detected: ' . implode( ', ', $normalized_schema ) ] : [ 'No JSON-LD structured data detected.' ] );

		// د) شواهد، منابع و تازگی محتوا (۰ تا ۱۵).
		$num_pts        = $has_numeric_evidence ? 5 : 0;
		$cite_pts       = ( $external_citations_count >= 1 || $blockquote_count >= 1 || $internal_links_count >= 2 )
			? 5
			: ( 1 === $internal_links_count ? 2 : 0 );
		$fresh_pts      = 'fresh' === $freshness_status ? 5 : ( 'aging' === $freshness_status ? 3 : 0 );
		$score_evidence = min( 15, $num_pts + $cite_pts + $fresh_pts );
		$ev_evidence    = [
			$has_numeric_evidence ? 'Concrete numeric/statistical or tabular data detected.' : 'No concrete numeric/statistical evidence detected.',
			sprintf( '%d external citation link(s), %d internal corroborating link(s), %d quote/cite block(s)', $external_citations_count, $internal_links_count, $blockquote_count ),
			null !== $freshness_days ? sprintf( 'Freshness: %s (%d days since last update)', $freshness_status, $freshness_days ) : 'Freshness: unknown (no modified timestamp supplied)',
		];

		// ه) دسترسی‌پذیری فنی و محتوایی (۰ تا ۱۵).
		if ( $is_noindex ) {
			$score_tech = 0;
			$ev_tech    = [ 'Page is marked noindex — blocked from search and AI citation indexing.' ];
		} else {
			$h1_pts     = 1 === $h1_count ? 5 : ( $h1_count > 1 ? 2 : 0 );
			$wc_pts     = $word_count >= 50 ? 5 : ( $word_count >= 20 ? 2 : 0 );
			$alt_pts    = $images_total > 0
				? ( 0 === $images_missing_alt ? 5 : ( $images_missing_alt < $images_total ? 2 : 0 ) )
				: ( $word_count >= 50 ? 5 : 0 );
			$score_tech = min( 15, $h1_pts + $wc_pts + $alt_pts );
			$ev_tech    = [
				sprintf( 'H1 count: %d | Main word count: %d | Indexable: yes', $h1_count, $word_count ),
				$images_total > 0
					? sprintf( 'Image ALT coverage: %d/%d images have alt text', max( 0, $images_total - $images_missing_alt ), $images_total )
					: 'No missing image ALT attributes detected.',
			];
		}

		$score = min( 100, $score_semantic + $score_clarity + $score_entity + $score_evidence + $score_tech );
		$grade = $score >= 80 ? 'A' : ( $score >= 65 ? 'B' : ( $score >= 45 ? 'C' : ( $score >= 25 ? 'D' : 'F' ) ) );

		$subscore_status = static function ( int $val, int $max ): string {
			$ratio = $max > 0 ? ( $val / $max ) : 0.0;
			return $ratio >= 0.75 ? 'strong' : ( $ratio >= 0.45 ? 'moderate' : 'weak' );
		};

		$recommendations = [];
		if ( $is_noindex ) {
			$recommendations[] = 'Remove noindex directive if this page should be eligible for search and AI citation indexing.';
		}
		if ( 1 !== $h1_count ) {
			$recommendations[] = 0 === $h1_count
				? 'Add a single clear H1 heading summarizing the core topic of the page.'
				: sprintf( 'Consolidate multiple H1 headings (%d found) into a single primary H1.', $h1_count );
		}
		if ( empty( $question_headings ) ) {
			$recommendations[] = 'Add 2-3 intent-matching or question-based H2/H3 headings (e.g., What/How or چیست/چگونه) reflecting real user queries.';
		}
		if ( empty( $direct_answers ) ) {
			$recommendations[] = 'Place a concise, self-contained answer paragraph (roughly 40-60 words) immediately after key H2/H3 headings.';
		}
		if ( ! $has_rich_blks ) {
			$recommendations[] = 'Break down key comparisons, criteria, or steps using structured lists (<ul>/<ol>), native <details> accordions, or an HTML <table> where appropriate.';
		}
		if ( empty( $matched_high_value ) ) {
			$recommendations[] = 'Add accurate entity-anchoring JSON-LD schema (e.g., Article, Course, Product, Organization, or Person) matching the page content.';
		}
		if ( 'stale' === $freshness_status ) {
			$recommendations[] = sprintf( 'Review and refresh outdated facts/dates (last updated %d days ago).', (int) $freshness_days );
		}
		if ( $images_total > 0 && $images_missing_alt > 0 ) {
			$recommendations[] = sprintf( 'Add descriptive ALT text to %d image(s) missing alt attributes.', $images_missing_alt );
		}

		return [
			'advisory_only'    => true,
			'methodology_note' => 'Advisory evidence-based diagnostic of content clarity, structured presentation, entity schema, freshness, and technical accessibility. This is not an official Google Search or AI citation ranking formula.',
			'score'            => $score,
			'grade'            => $grade,
			'breakdown'        => [
				'semantic_structure'      => $score_semantic,
				'answer_clarity'          => $score_clarity,
				'entity_schema_integrity' => $score_entity,
				'evidence_and_freshness'  => $score_evidence,
				'technical_accessibility' => $score_tech,
			],
			'subscores'        => [
				'semantic_structure'      => [
					'score'    => $score_semantic,
					'max'      => 25,
					'status'   => $subscore_status( $score_semantic, 25 ),
					'evidence' => $ev_semantic,
				],
				'answer_clarity'          => [
					'score'    => $score_clarity,
					'max'      => 25,
					'status'   => $subscore_status( $score_clarity, 25 ),
					'evidence' => $ev_clarity,
				],
				'entity_schema_integrity' => [
					'score'    => $score_entity,
					'max'      => 20,
					'status'   => $subscore_status( $score_entity, 20 ),
					'evidence' => $ev_entity,
				],
				'evidence_and_freshness'  => [
					'score'    => $score_evidence,
					'max'      => 15,
					'status'   => $subscore_status( $score_evidence, 15 ),
					'evidence' => $ev_evidence,
				],
				'technical_accessibility' => [
					'score'    => $score_tech,
					'max'      => 15,
					'status'   => $subscore_status( $score_tech, 15 ),
					'evidence' => $ev_tech,
				],
			],
			'signals'          => [
				'h1_count'                  => $h1_count,
				'word_count'                => $word_count,
				'headings_evaluated'        => $total_headings_evaluated,
				'question_headings_count'   => $q_count,
				'question_headings_samples' => array_slice( $question_headings, 0, 5 ),
				'direct_answers_count'      => $da_count,
				'near_direct_answers_count' => $near_direct_answers,
				'direct_answers_samples'    => array_slice( $direct_answers, 0, 5 ),
				'tables_count'              => $tables_count,
				'lists_count'               => $lists_count,
				'list_items_count'          => $list_items_count,
				'details_count'             => $details_count,
				'dl_count'                  => $dl_count,
				'blockquote_count'          => $blockquote_count,
				'has_numeric_evidence'      => $has_numeric_evidence,
				'external_citations_count'  => $external_citations_count,
				'internal_links_count'      => $internal_links_count,
				'images_total'              => $images_total,
				'images_missing_alt'        => $images_missing_alt,
				'freshness_days'            => $freshness_days,
				'freshness_status'          => $freshness_status,
				'is_noindex'                => $is_noindex,
				'has_schema'                => $has_schema,
				'schema_types'              => $normalized_schema,
				'high_value_schema'         => $matched_high_value,
			],
			'recommendations'  => $recommendations,
		];
	}

	private static function resolve_root_node( \DOMDocument $dom, \DOMXPath $xpath, string $scope ): ?\DOMNode {
		if ( 'main' === $scope ) {
			$selectors = [
				'//main',
				'//*[@role="main"]',
				'//article',
				'//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
				'//*[contains(concat(" ", normalize-space(@class), " "), " elementor-location-single ")]',
			];
			foreach ( $selectors as $expr ) {
				$nodes = $xpath->query( $expr );
				if ( $nodes && $nodes->length > 0 ) {
					return $nodes->item( 0 );
				}
			}
		}

		$body_nodes = $xpath->query( '//body' );
		return ( $body_nodes && $body_nodes->length > 0 ) ? $body_nodes->item( 0 ) : $dom->documentElement;
	}

	private static function is_question_heading( string $heading ): bool {
		$h = trim( $heading );
		if ( '' === $h ) {
			return false;
		}
		if ( false !== strpos( $h, '?' ) || false !== strpos( $h, '؟' ) ) {
			return true;
		}
		if ( preg_match( '/^(?:what|how|why|when|where|which|who|can|does|do|is|are|should)\b/i', $h ) ) {
			return true;
		}
		if ( preg_match( '/(?:^|\s)(?:چیست|چگونه|چطور|چرا|کدام|آیا|چند|چه\s+کسی|چه\s+زمانی)(?:\s|$)/u', $h ) ) {
			return true;
		}
		return false;
	}

	private static function find_next_paragraph_after_heading( \DOMNode $heading ): string {
		$sib = $heading->nextSibling;
		$hops = 0;
		while ( null !== $sib && $hops < 6 ) {
			if ( XML_ELEMENT_NODE === $sib->nodeType ) {
				$tag = strtolower( $sib->nodeName );
				if ( 'p' === $tag ) {
					$txt = self::clean_text( $sib->textContent );
					if ( '' !== $txt ) {
						return $txt;
					}
				} elseif ( in_array( $tag, [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ], true ) ) {
					return '';
				} elseif ( 'div' === $tag || 'section' === $tag ) {
					// Elementor/Gutenberg wrapper div around the following paragraph.
					foreach ( $sib->childNodes as $child ) {
						if ( XML_ELEMENT_NODE === $child->nodeType && 'p' === strtolower( $child->nodeName ) ) {
							$txt = self::clean_text( $child->textContent );
							if ( '' !== $txt ) {
								return $txt;
							}
						}
					}
				}
				++$hops;
			}
			$sib = $sib->nextSibling;
		}
		return '';
	}

	private static function render_node_to_markdown( \DOMNode $node, int $depth = 0 ): string {
		if ( $depth > 25 ) {
			return '';
		}
		if ( XML_TEXT_NODE === $node->nodeType ) {
			return (string) preg_replace( '/\s+/u', ' ', (string) $node->nodeValue );
		}
		if ( XML_ELEMENT_NODE !== $node->nodeType ) {
			return '';
		}

		$tag = strtolower( $node->nodeName );

		if ( in_array( $tag, [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ], true ) ) {
			$level = (int) substr( $tag, 1 );
			$text  = self::clean_text( $node->textContent );
			return '' !== $text ? "\n\n" . str_repeat( '#', $level ) . ' ' . $text . "\n\n" : '';
		}

		if ( 'br' === $tag ) {
			return "\n";
		}

		if ( 'hr' === $tag ) {
			return "\n\n---\n\n";
		}

		if ( 'a' === $tag && $node instanceof \DOMElement ) {
			$href = trim( (string) $node->getAttribute( 'href' ) );
			$text = self::clean_text( $node->textContent );
			if ( '' === $text ) {
				return '';
			}
			if ( '' === $href || 0 === stripos( $href, 'javascript:' ) ) {
				return $text;
			}
			return '[' . $text . '](' . $href . ')';
		}

		if ( 'strong' === $tag || 'b' === $tag ) {
			$text = self::clean_text( $node->textContent );
			return '' !== $text ? '**' . $text . '**' : '';
		}

		if ( 'em' === $tag || 'i' === $tag ) {
			$text = self::clean_text( $node->textContent );
			return '' !== $text ? '*' . $text . '*' : '';
		}

		if ( 'code' === $tag ) {
			$text = trim( (string) $node->textContent );
			return '' !== $text ? '`' . str_replace( '`', "'", $text ) . '`' : '';
		}

		if ( 'pre' === $tag ) {
			$text = trim( (string) $node->textContent );
			return '' !== $text ? "\n\n```\n" . $text . "\n```\n\n" : '';
		}

		if ( 'blockquote' === $tag ) {
			$text = self::clean_text( $node->textContent );
			return '' !== $text ? "\n\n> " . $text . "\n\n" : '';
		}

		if ( 'table' === $tag ) {
			return self::render_table_to_markdown( $node );
		}

		if ( 'ul' === $tag || 'ol' === $tag ) {
			$lines = [];
			$idx   = 1;
			foreach ( $node->childNodes as $child ) {
				if ( XML_ELEMENT_NODE === $child->nodeType && 'li' === strtolower( $child->nodeName ) ) {
					$item_text = trim( self::render_children_to_markdown( $child, $depth + 1 ) );
					$item_text = (string) preg_replace( '/\s+/u', ' ', $item_text );
					if ( '' !== $item_text ) {
						$prefix  = 'ol' === $tag ? ( $idx++ . '. ' ) : '- ';
						$lines[] = $prefix . $item_text;
					}
				}
			}
			return ! empty( $lines ) ? "\n\n" . implode( "\n", $lines ) . "\n\n" : '';
		}

		if ( 'p' === $tag ) {
			$inner = trim( self::render_children_to_markdown( $node, $depth + 1 ) );
			return '' !== $inner ? "\n\n" . $inner . "\n\n" : '';
		}

		$inner = self::render_children_to_markdown( $node, $depth + 1 );
		if ( in_array( $tag, [ 'div', 'section', 'article', 'main' ], true ) && '' !== trim( $inner ) ) {
			return "\n\n" . trim( $inner ) . "\n\n";
		}

		return $inner;
	}

	private static function render_children_to_markdown( \DOMNode $node, int $depth ): string {
		$buf = '';
		foreach ( $node->childNodes as $child ) {
			$buf .= self::render_node_to_markdown( $child, $depth );
		}
		return $buf;
	}

	private static function render_table_to_markdown( \DOMNode $table ): string {
		$rows = [];
		$tr_list = [];
		self::collect_table_rows( $table, $tr_list );

		foreach ( $tr_list as $tr ) {
			$cells = [];
			foreach ( $tr->childNodes as $cell ) {
				if ( XML_ELEMENT_NODE === $cell->nodeType && in_array( strtolower( $cell->nodeName ), [ 'th', 'td' ], true ) ) {
					$cells[] = str_replace( '|', '\\|', self::clean_text( $cell->textContent ) );
				}
			}
			if ( ! empty( $cells ) ) {
				$rows[] = $cells;
			}
		}

		if ( empty( $rows ) ) {
			return '';
		}

		$col_count = max( array_map( 'count', $rows ) );
		if ( $col_count < 1 ) {
			return '';
		}

		$lines = [];
		foreach ( $rows as $idx => $cells ) {
			$padded  = array_pad( $cells, $col_count, '' );
			$lines[] = '| ' . implode( ' | ', $padded ) . ' |';
			if ( 0 === $idx ) {
				$lines[] = '| ' . implode( ' | ', array_fill( 0, $col_count, '---' ) ) . ' |';
			}
		}

		return "\n\n" . implode( "\n", $lines ) . "\n\n";
	}

	/**
	 * @param \DOMNode[] $out
	 */
	private static function collect_table_rows( \DOMNode $node, array &$out ): void {
		foreach ( $node->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			$tag = strtolower( $child->nodeName );
			if ( 'tr' === $tag ) {
				$out[] = $child;
			} elseif ( in_array( $tag, [ 'thead', 'tbody', 'tfoot' ], true ) ) {
				self::collect_table_rows( $child, $out );
			}
		}
	}

	private static function trim_utf8_bytes( string $text, int $max_bytes ): string {
		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return rtrim( mb_strcut( $text, 0, $max_bytes, 'UTF-8' ) );
		}
		$cut = substr( $text, 0, $max_bytes );
		// جلوگیری از بریدن وسط کاراکتر چندبایتی UTF-8.
		return rtrim( (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut ) );
	}
}
