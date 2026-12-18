<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_SEO_MCP\MCP\Finding_Formatter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared-hosting-safe near-duplicate & exact-duplicate content detector.
 * Uses inverted-index top-K discriminative token pruning + weighted cosine similarity.
 */
class Content_Similarity_Engine {

	private Content_Indexer $indexer;

	public function __construct( ?Content_Indexer $indexer = null ) {
		$this->indexer = $indexer ?? new Content_Indexer();
	}

	/**
	 * Detect exact and near-duplicate content across indexed posts/pages/products.
	 *
	 * @param array<string, mixed> $args {
	 *     @type string $post_type       Optional post_type filter (post, page, product).
	 *     @type float  $min_similarity  Minimum cosine similarity (0.40..0.95, default 0.70).
	 *     @type int    $min_words       Minimum word count (default 40).
	 *     @type int    $max_posts       Max documents to scan (10..1500, default 500).
	 *     @type int    $limit           Max pairs to return (1..50, default 20).
	 *     @type float  $time_budget_sec Time budget in seconds (default 6.0).
	 * }
	 * @return array<string, mixed>
	 */
	public function detect_near_duplicates( array $args = [] ): array {
		$started_at      = microtime( true );
		$post_type       = isset( $args['post_type'] ) && is_string( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : '';
		$min_similarity  = max( 0.40, min( 0.95, (float) ( $args['min_similarity'] ?? 0.70 ) ) );
		$min_words       = max( 1, (int) ( $args['min_words'] ?? 40 ) );
		$max_posts       = max( 10, min( 1500, (int) ( $args['max_posts'] ?? 500 ) ) );
		$limit           = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$time_budget_sec = max( 1.0, min( 15.0, (float) ( $args['time_budget_sec'] ?? 6.0 ) ) );

		$docs             = $this->load_documents( $post_type, $min_words, $max_posts );
		$doc_count        = count( $docs );
		$budget_exhausted = false;

		if ( $doc_count < 2 ) {
			return [
				'scanned_posts'             => $doc_count,
				'candidate_pairs_evaluated' => 0,
				'pairs_count'               => 0,
				'pairs'                     => [],
				'findings'                  => [],
				'budget_exhausted'          => false,
				'elapsed_ms'                => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			];
		}

		// Compute document frequency (DF) for IDF weighting & common-token pruning.
		$df = [];
		foreach ( $docs as $doc ) {
			foreach ( $doc['tokens'] as $tok => $weight ) {
				$df[ $tok ] = ( $df[ $tok ] ?? 0 ) + 1;
			}
		}

		// Build inverted index over top-K highest-TF/IDF tokens per doc, skipping >30% DF tokens on larger corpora.
		$max_df_threshold = $doc_count >= 15 ? (int) floor( $doc_count * 0.30 ) : max( 2, (int) floor( $doc_count * 0.85 ) );
		$inverted         = [];
		$hash_buckets     = [];
		$norms            = [];

		foreach ( $docs as $pid => $doc ) {
			if ( '' !== $doc['content_hash'] ) {
				$hash_buckets[ $doc['content_hash'] ][] = $pid;
			}

			$tfidf   = [];
			$norm_sq = 0.0;
			foreach ( $doc['tokens'] as $tok => $tf ) {
				$doc_freq = $df[ $tok ] ?? 1;
				$idf      = log( 1.0 + ( $doc_count / max( 1, $doc_freq ) ) );
				$w        = (float) $tf * $idf;
				if ( $doc_freq <= $max_df_threshold ) {
					$norm_sq      += $w * $w;
					$tfidf[ $tok ] = $w;
				}
			}
			$docs[ $pid ]['tfidf'] = $tfidf;
			$norms[ $pid ]         = sqrt( $norm_sq );

			arsort( $tfidf, SORT_NUMERIC );
			$top_k = array_slice( array_keys( $tfidf ), 0, 25 );
			foreach ( $top_k as $tok ) {
				$inverted[ $tok ][] = $pid;
			}
		}

		// Candidate pair generation: pairs sharing >= 2 discriminative tokens, plus identical content_hash.
		$pair_shared = [];
		foreach ( $hash_buckets as $pids ) {
			$n = count( $pids );
			if ( $n < 2 ) {
				continue;
			}
			for ( $i = 0; $i < $n; $i++ ) {
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$a = min( $pids[ $i ], $pids[ $j ] );
					$b = max( $pids[ $i ], $pids[ $j ] );
					$pair_shared[ $a . ':' . $b ] = 999;
				}
			}
		}

		foreach ( $inverted as $pids ) {
			$n = count( $pids );
			if ( $n < 2 || $n > 150 ) {
				continue;
			}
			for ( $i = 0; $i < $n; $i++ ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$budget_exhausted = true;
					break 2;
				}
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$a   = min( $pids[ $i ], $pids[ $j ] );
					$b   = max( $pids[ $i ], $pids[ $j ] );
					$key = $a . ':' . $b;
					$pair_shared[ $key ] = ( $pair_shared[ $key ] ?? 0 ) + 1;
				}
			}
		}

		$pairs               = [];
		$candidates_checked  = 0;

		foreach ( $pair_shared as $key => $shared_cnt ) {
			if ( $shared_cnt < 2 ) {
				continue;
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				break;
			}

			[ $a_str, $b_str ] = explode( ':', $key, 2 );
			$a = (int) $a_str;
			$b = (int) $b_str;
			$candidates_checked++;

			$doc_a     = $docs[ $a ];
			$doc_b     = $docs[ $b ];
			$same_hash = '' !== $doc_a['content_hash'] && $doc_a['content_hash'] === $doc_b['content_hash'];

			if ( $same_hash ) {
				$similarity    = 1.0;
				$shared_tokens = array_slice( array_keys( $doc_a['tokens'] ), 0, 8 );
			} else {
				$na = $norms[ $a ] ?? 0.0;
				$nb = $norms[ $b ] ?? 0.0;
				if ( $na <= 0.0 || $nb <= 0.0 ) {
					continue;
				}
				$dot           = 0.0;
				$shared_tokens = [];
				$vec_a         = $doc_a['tfidf'];
				$vec_b         = $doc_b['tfidf'];
				if ( count( $vec_a ) > count( $vec_b ) ) {
					$tmp   = $vec_a;
					$vec_a = $vec_b;
					$vec_b = $tmp;
				}
				foreach ( $vec_a as $tok => $wa ) {
					if ( isset( $vec_b[ $tok ] ) ) {
						$dot += $wa * $vec_b[ $tok ];
						$shared_tokens[ $tok ] = $wa + $vec_b[ $tok ];
					}
				}
				$similarity = round( $dot / ( $na * $nb ), 4 );
				arsort( $shared_tokens, SORT_NUMERIC );
				$shared_tokens = array_slice( array_keys( $shared_tokens ), 0, 8 );
			}

			if ( $similarity < $min_similarity ) {
				continue;
			}

			$classification = ( $same_hash || $similarity >= 0.95 ) ? 'exact_duplicate' : 'near_duplicate';
			$rec_action     = 'exact_duplicate' === $classification ? 'merge_or_canonicalize' : 'differentiate_copy';

			$pairs[] = [
				'post_a'             => [
					'post_id'    => $a,
					'post_type'  => $doc_a['post_type'],
					'title'      => $doc_a['title'],
					'url_path'   => $doc_a['url_path'],
					'word_count' => $doc_a['word_count'],
				],
				'post_b'             => [
					'post_id'    => $b,
					'post_type'  => $doc_b['post_type'],
					'title'      => $doc_b['title'],
					'url_path'   => $doc_b['url_path'],
					'word_count' => $doc_b['word_count'],
				],
				'similarity'         => $similarity,
				'classification'     => $classification,
				'shared_tokens'      => $shared_tokens,
				'recommended_action' => $rec_action,
			];
		}

		usort( $pairs, static fn( array $x, array $y ): int => $y['similarity'] <=> $x['similarity'] );
		$pairs = array_slice( $pairs, 0, $limit );

		$findings = [];
		foreach ( $pairs as $pair ) {
			$is_exact   = 'exact_duplicate' === $pair['classification'];
			$findings[] = Finding_Formatter::make(
				'sim-' . $pair['post_a']['post_id'] . '-' . $pair['post_b']['post_id'],
				$is_exact ? 'exact_duplicate_content' : 'near_duplicate_content',
				$is_exact ? 'high' : 'medium',
				min( 0.98, max( 0.65, $pair['similarity'] ) ),
				[ $pair['post_a']['url_path'], $pair['post_b']['url_path'] ],
				[
					'similarity'     => $pair['similarity'],
					'classification' => $pair['classification'],
					'shared_tokens'  => $pair['shared_tokens'],
				],
				[
					'summary' => sprintf(
						'%s detected (%.0f%% similarity) between #%d (%s) and #%d (%s). Action: %s.',
						$is_exact ? 'Exact duplicate' : 'Near-duplicate',
						$pair['similarity'] * 100,
						$pair['post_a']['post_id'],
						$pair['post_a']['url_path'],
						$pair['post_b']['post_id'],
						$pair['post_b']['url_path'],
						$pair['recommended_action']
					),
				],
				true
			);
		}

		return [
			'scanned_posts'             => $doc_count,
			'candidate_pairs_evaluated' => $candidates_checked,
			'pairs_count'               => count( $pairs ),
			'pairs'                     => $pairs,
			'findings'                  => $findings,
			'budget_exhausted'          => $budget_exhausted,
			'elapsed_ms'                => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
		];
	}

	/**
	 * Load token vectors from Content_Indexer, falling back to published posts if not yet indexed.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function load_documents( string $post_type, int $min_words, int $max_posts ): array {
		$docs    = [];
		$last_id = 0;
		$cols    = [ 'post_id', 'post_type', 'url_path', 'title', 'tokens_json', 'word_count', 'content_hash' ];

		while ( count( $docs ) < $max_posts ) {
			$batch = $this->indexer->stream_indexed_rows( $cols, $last_id, 500 );
			if ( empty( $batch ) ) {
				break;
			}
			foreach ( $batch as $row ) {
				$pid     = (int) ( $row['post_id'] ?? 0 );
				$last_id = max( $last_id, $pid );
				if ( $pid <= 0 ) {
					continue;
				}
				$row_type = sanitize_key( (string) ( $row['post_type'] ?? 'post' ) );
				if ( '' !== $post_type && $row_type !== $post_type ) {
					continue;
				}
				$wc = (int) ( $row['word_count'] ?? 0 );
				if ( $wc < $min_words ) {
					continue;
				}
				$tokens = $this->parse_tokens_json( (string) ( $row['tokens_json'] ?? '[]' ) );
				if ( empty( $tokens ) ) {
					continue;
				}
				$docs[ $pid ] = [
					'post_id'      => $pid,
					'post_type'    => $row_type,
					'url_path'     => (string) ( $row['url_path'] ?? '/' ),
					'title'        => (string) ( $row['title'] ?? '' ),
					'word_count'   => $wc,
					'content_hash' => (string) ( $row['content_hash'] ?? '' ),
					'tokens'       => $tokens,
				];
				if ( count( $docs ) >= $max_posts ) {
					break;
				}
			}
			if ( count( $batch ) < 500 ) {
				break;
			}
		}

		// Graceful fallback for unindexed published posts if index is sparse.
		if ( count( $docs ) < $max_posts && class_exists( '\\WP_Query' ) ) {
			$query_types = '' !== $post_type ? [ $post_type ] : [ 'post', 'page', 'product' ];
			$q           = new \WP_Query(
				[
					'post_type'      => $query_types,
					'post_status'    => 'publish',
					'posts_per_page' => min( 100, $max_posts - count( $docs ) ),
					'orderby'        => 'ID',
					'order'          => 'ASC',
				]
			);
			$posts = is_array( $q->posts ?? null ) ? $q->posts : [];
			foreach ( is_array( $posts ) ? $posts : [] as $p ) {
				if ( ! is_object( $p ) || empty( $p->ID ) || isset( $docs[ (int) $p->ID ] ) ) {
					continue;
				}
				$raw_text = trim( (string) ( $p->post_title ?? '' ) . ' ' . (string) ( $p->post_excerpt ?? '' ) . ' ' . wp_strip_all_tags( (string) ( $p->post_content ?? '' ) ) );
				$tokens   = $this->tokenize_text( $raw_text );
				$wc       = array_sum( $tokens );
				if ( $wc < $min_words || empty( $tokens ) ) {
					continue;
				}
				$docs[ (int) $p->ID ] = [
					'post_id'      => (int) $p->ID,
					'post_type'    => sanitize_key( (string) ( $p->post_type ?? 'post' ) ),
					'url_path'     => (string) wp_parse_url( (string) get_permalink( (int) $p->ID ), PHP_URL_PATH ) ?: '/',
					'title'        => (string) ( $p->post_title ?? '' ),
					'word_count'   => $wc,
					'content_hash' => hash( 'sha256', $raw_text ),
					'tokens'       => $tokens,
				];
			}
		}

		return $docs;
	}

	/**
	 * @return array<string, float>
	 */
	private function parse_tokens_json( string $json ): array {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}
		$out = [];
		foreach ( $decoded as $k => $v ) {
			if ( is_string( $k ) && is_numeric( $v ) ) {
				$tok = trim( strtolower( $k ) );
				if ( '' !== $tok ) {
					$out[ $tok ] = (float) $v;
				}
			} elseif ( is_string( $v ) ) {
				$tok = trim( strtolower( $v ) );
				if ( '' !== $tok ) {
					$out[ $tok ] = ( $out[ $tok ] ?? 0.0 ) + 1.0;
				}
			}
		}
		return $out;
	}

	/**
	 * @return array<string, float>
	 */
	private function tokenize_text( string $text ): array {
		$clean = strtolower( (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text ) );
		$parts = preg_split( '/\s+/u', trim( $clean ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return [];
		}
		$out = [];
		foreach ( $parts as $w ) {
			if ( strlen( $w ) < 2 ) {
				continue;
			}
			$out[ $w ] = ( $out[ $w ] ?? 0.0 ) + 1.0;
		}
		return $out;
	}
}
