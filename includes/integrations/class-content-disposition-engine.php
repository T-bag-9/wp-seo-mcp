<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unified Content Disposition Engine: fuses Content_Indexer, GSC_Store, WordPress/WooCommerce,
 * and Content_Similarity_Engine signals (zero external HTTP calls) into deterministic lifecycle verdicts:
 * KEEP | REFRESH | MERGE | REDIRECT_301 | NOINDEX | PRUNE.
 */
class Content_Disposition_Engine {

	public const VERDICT_KEEP         = 'KEEP';
	public const VERDICT_REFRESH      = 'REFRESH';
	public const VERDICT_MERGE        = 'MERGE';
	public const VERDICT_REDIRECT_301 = 'REDIRECT_301';
	public const VERDICT_NOINDEX      = 'NOINDEX';
	public const VERDICT_PRUNE        = 'PRUNE';

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Content_Indexer $indexer;
	private ?GSC_Store $gsc_store;
	private ?Preflight_Analyzer $preflight;
	private Content_Similarity_Engine $similarity_engine;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		Content_Indexer $indexer,
		?GSC_Store $gsc_store = null,
		?Preflight_Analyzer $preflight = null,
		?Content_Similarity_Engine $similarity_engine = null
	) {
		$this->guard             = $guard;
		$this->adapter           = $adapter;
		$this->indexer           = $indexer;
		$this->gsc_store         = $gsc_store;
		$this->preflight         = $preflight;
		$this->similarity_engine = $similarity_engine ?? new Content_Similarity_Engine( $indexer );
	}

	/**
	 * Analyze published content and assign deterministic disposition verdicts.
	 *
	 * @param array<string, mixed> $args {
	 *     @type string $post_type       Optional post_type filter.
	 *     @type int    $post_id         Optional single post ID mode.
	 *     @type int    $days            GSC lookback days (28..180, default 90).
	 *     @type int    $limit           Max posts to return (1..100, default 30).
	 *     @type int    $stale_days      Age threshold in days (default 365).
	 *     @type float  $time_budget_sec Time budget in seconds (default 6.0).
	 * }
	 * @return array<string, mixed>
	 */
	public function analyze_site_disposition( array $args = [] ): array {
		$started_at      = microtime( true );
		$post_type       = isset( $args['post_type'] ) && is_string( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : '';
		$single_post_id  = max( 0, (int) ( $args['post_id'] ?? 0 ) );
		$days            = max( 28, min( 180, (int) ( $args['days'] ?? 90 ) ) );
		$limit           = max( 1, min( 100, (int) ( $args['limit'] ?? 30 ) ) );
		$stale_days      = max( 30, (int) ( $args['stale_days'] ?? 365 ) );
		$time_budget_sec = max( 1.0, min( 15.0, (float) ( $args['time_budget_sec'] ?? 6.0 ) ) );

		$candidates = $this->load_candidate_posts( $post_type, $single_post_id, $limit );
		$gsc_curr   = $this->load_gsc_map( $days, 0 );
		$gsc_prev   = $this->load_gsc_map( $days, $days );

		$sim_res   = $this->similarity_engine->detect_near_duplicates(
			[
				'post_type'       => $post_type,
				'min_similarity'  => 0.75,
				'min_words'       => 20,
				'max_posts'       => 250,
				'limit'           => 50,
				'time_budget_sec' => min( 2.5, $time_budget_sec / 2 ),
			]
		);
		$sim_pairs = is_array( $sim_res['pairs'] ?? null ) ? $sim_res['pairs'] : [];

		// Index similarity pairs by post_id -> strongest sibling.
		$dup_map = [];
		foreach ( $sim_pairs as $pair ) {
			$a   = (int) ( $pair['post_a']['post_id'] ?? 0 );
			$b   = (int) ( $pair['post_b']['post_id'] ?? 0 );
			$sim = (float) ( $pair['similarity'] ?? 0.0 );
			if ( $a <= 0 || $b <= 0 ) {
				continue;
			}
			if ( ! isset( $dup_map[ $a ] ) || $sim > $dup_map[ $a ]['similarity'] ) {
				$dup_map[ $a ] = [ 'sibling_id' => $b, 'similarity' => $sim ];
			}
			if ( ! isset( $dup_map[ $b ] ) || $sim > $dup_map[ $b ]['similarity'] ) {
				$dup_map[ $b ] = [ 'sibling_id' => $a, 'similarity' => $sim ];
			}
		}

		$summary = [
			self::VERDICT_KEEP         => 0,
			self::VERDICT_REFRESH      => 0,
			self::VERDICT_MERGE        => 0,
			self::VERDICT_REDIRECT_301 => 0,
			self::VERDICT_NOINDEX      => 0,
			self::VERDICT_PRUNE        => 0,
		];
		$items                   = [];
		$bundle_ready_operations = [];
		$findings                = [];
		$budget_exhausted        = false;
		$now                     = time();

		foreach ( $candidates as $post ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				break;
			}

			$pid      = (int) $post->ID;
			$url_path = Path_Normalizer::normalize_path( (string) get_permalink( $pid ) );
			$idx_row  = $this->indexer->get_row( $pid );

			$word_count = is_array( $idx_row ) && isset( $idx_row['word_count'] )
				? (int) $idx_row['word_count']
				: $this->count_words_fallback( $post );
			$inbound_count = is_array( $idx_row ) && isset( $idx_row['inbound_count'] )
				? (int) $idx_row['inbound_count']
				: 0;
			$click_depth = is_array( $idx_row ) && isset( $idx_row['click_depth'] )
				? (int) $idx_row['click_depth']
				: -1;
			$is_noindex = is_array( $idx_row ) && ! empty( $idx_row['is_noindex'] );

			$curr_metrics = $gsc_curr['by_id'][ $pid ] ?? $gsc_curr['by_path'][ $url_path ] ?? [ 'clicks' => 0, 'impressions' => 0, 'position' => 0.0 ];
			$prev_metrics = $gsc_prev['by_id'][ $pid ] ?? $gsc_prev['by_path'][ $url_path ] ?? [ 'clicks' => 0, 'impressions' => 0, 'position' => 0.0 ];

			$clicks      = (int) ( $curr_metrics['clicks'] ?? 0 );
			$impressions = (int) ( $curr_metrics['impressions'] ?? 0 );
			$prev_clicks = (int) ( $prev_metrics['clicks'] ?? 0 );
			$declining   = $prev_clicks > 0 && $clicks < (int) floor( $prev_clicks * 0.7 );

			$mod_ts   = strtotime( (string) ( $post->post_modified_gmt ?: $post->post_date_gmt ?: 'now' ) );
			$age_days = false !== $mod_ts ? max( 0, (int) floor( ( $now - $mod_ts ) / 86400 ) ) : 0;

			$is_product   = 'product' === $post->post_type;
			$stock_status = $is_product ? (string) get_post_meta( $pid, '_stock_status', true ) : '';
			$total_sales  = $is_product ? (int) get_post_meta( $pid, 'total_sales', true ) : 0;
			$out_of_stock = $is_product && 'outofstock' === $stock_status;

			$dup_info     = $dup_map[ $pid ] ?? null;
			$merge_target = 0;
			if ( is_array( $dup_info ) ) {
				$sib_id       = (int) $dup_info['sibling_id'];
				$sib_metrics  = $gsc_curr['by_id'][ $sib_id ] ?? [ 'clicks' => 0, 'impressions' => 0 ];
				$sib_idx      = $this->indexer->get_row( $sib_id );
				$sib_clicks   = (int) ( $sib_metrics['clicks'] ?? 0 );
				$sib_inbound  = (int) ( $sib_idx['inbound_count'] ?? 0 );
				$sib_words    = (int) ( $sib_idx['word_count'] ?? 0 );

				$self_score = ( $clicks * 100 ) + ( $impressions ) + ( $inbound_count * 20 ) + $word_count;
				$sib_score  = ( $sib_clicks * 100 ) + ( (int) ( $sib_metrics['impressions'] ?? 0 ) ) + ( $sib_inbound * 20 ) + $sib_words;

				if ( $sib_score > $self_score || ( $sib_score === $self_score && $sib_id < $pid ) ) {
					$merge_target = $sib_id;
				}
			}

			// Deterministic verdict assignment.
			$verdict      = self::VERDICT_KEEP;
			$confidence   = 0.85;
			$reason_codes = [];
			$extra        = [];

			if ( $merge_target > 0 ) {
				$verdict        = self::VERDICT_MERGE;
				$confidence     = min( 0.96, max( 0.78, (float) $dup_info['similarity'] ) );
				$reason_codes[] = 'near_duplicate_weaker_sibling';
				$extra['merge_target_post_id'] = $merge_target;
				$extra['similarity']           = $dup_info['similarity'];
			} elseif ( $out_of_stock && 0 === $clicks && 0 === $total_sales ) {
				$verdict        = self::VERDICT_REDIRECT_301;
				$confidence     = 0.88;
				$reason_codes[] = 'out_of_stock_zero_demand';
			} elseif ( 0 === $clicks && 0 === $total_sales && $age_days >= $stale_days && $inbound_count > 0 && $word_count < 200 ) {
				$verdict        = self::VERDICT_REDIRECT_301;
				$confidence     = 0.82;
				$reason_codes[] = 'stale_thin_with_inbound_links';
			} elseif ( ( $impressions >= 100 || $clicks >= 5 || $inbound_count >= 3 ) && ( $age_days >= $stale_days || $declining ) ) {
				$verdict        = self::VERDICT_REFRESH;
				$confidence     = 0.86;
				if ( $age_days >= $stale_days ) {
					$reason_codes[] = 'stale_proven_demand';
				}
				if ( $declining ) {
					$reason_codes[] = 'declining_gsc_clicks';
				}
			} elseif ( 0 === $clicks && 0 === $total_sales && 0 === $inbound_count && $age_days >= $stale_days && $word_count < 150 ) {
				$verdict        = self::VERDICT_PRUNE;
				$confidence     = 0.84;
				$reason_codes[] = 'zero_clicks_zero_sales_zero_inbound_stale_thin';
				$extra['blast_radius_note'] = 'Verify no external backlinks or active campaign URLs before trashing.';
			} elseif ( 0 === $clicks && 0 === $total_sales && $inbound_count <= 1 && ( $word_count < 250 || $this->is_utility_slug( (string) $post->post_name ) ) ) {
				$verdict        = self::VERDICT_NOINDEX;
				$confidence     = 0.82;
				$reason_codes[] = $this->is_utility_slug( (string) $post->post_name ) ? 'utility_page_low_search_value' : 'thin_low_value_zero_clicks';
			} else {
				$verdict        = self::VERDICT_KEEP;
				$confidence     = 0.90;
				$reason_codes[] = $clicks > 0 || $total_sales > 0 ? 'active_traffic_or_sales' : 'healthy_or_recent';
			}

			$summary[ $verdict ]++;

			$item = array_merge(
				[
					'post_id'                 => $pid,
					'post_type'               => $post->post_type,
					'title'                   => (string) $post->post_title,
					'url_path'                => $url_path,
					'verdict'                 => $verdict,
					'confidence'              => $confidence,
					'reason_codes'            => $reason_codes,
					'requires_human_approval' => self::VERDICT_KEEP !== $verdict,
					'signals'                 => [
						'word_count'    => $word_count,
						'inbound_count' => $inbound_count,
						'click_depth'   => $click_depth,
						'is_noindex'    => $is_noindex,
						'age_days'      => $age_days,
						'gsc_clicks'    => $clicks,
						'gsc_impr'      => $impressions,
						'woo_sales'     => $total_sales,
					],
				],
				$extra
			);
			$items[] = $item;

			if ( self::VERDICT_NOINDEX === $verdict && ! $is_noindex ) {
				$bundle_ready_operations[] = [
					'tool'   => 'update_seo_metadata',
					'params' => [
						'post_id'        => $pid,
						'robots_noindex' => true,
					],
				];
			} elseif ( self::VERDICT_REDIRECT_301 === $verdict ) {
				$bundle_ready_operations[] = [
					'tool'   => 'manage_404_and_redirects',
					'params' => [
						'action'      => 'propose_redirect',
						'source_uri'  => $url_path,
						'target_url'  => home_url( '/' ),
						'header_code' => 301,
					],
				];
			}

			if ( self::VERDICT_KEEP !== $verdict ) {
				$sev        = in_array( $verdict, [ self::VERDICT_MERGE, self::VERDICT_PRUNE ], true ) ? 'high' : 'medium';
				$findings[] = Finding_Formatter::make(
					'disp-' . $pid . '-' . strtolower( $verdict ),
					'content_disposition_' . strtolower( $verdict ),
					$sev,
					$confidence,
					[ $url_path ],
					$item['signals'],
					[ 'summary' => sprintf( 'Post #%d (%s): recommended disposition %s (%s).', $pid, $url_path, $verdict, implode( ', ', $reason_codes ) ) ],
					true
				);
			}
		}

		return [
			'days'                    => $days,
			'stale_days'              => $stale_days,
			'analyzed_count'          => count( $items ),
			'summary'                 => $summary,
			'items'                   => $items,
			'bundle_ready_operations' => $bundle_ready_operations,
			'findings'                => $findings,
			'budget_exhausted'        => $budget_exhausted,
			'elapsed_ms'              => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
		];
	}

	/**
	 * @return array<int, object>
	 */
	private function load_candidate_posts( string $post_type, int $single_post_id, int $limit ): array {
		if ( $single_post_id > 0 ) {
			$post = get_post( $single_post_id );
			return $post ? [ $post ] : [];
		}

		$types = '' !== $post_type ? [ $post_type ] : [ 'post', 'page', 'product' ];
		$q     = new \WP_Query(
			[
				'post_type'      => $types,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			]
		);
		return is_array( $q->posts ?? null ) ? $q->posts : [];
	}

	/**
	 * @return array{by_id: array<int, array<string, mixed>>, by_path: array<string, array<string, mixed>>}
	 */
	private function load_gsc_map( int $days, int $offset_days ): array {
		$out = [ 'by_id' => [], 'by_path' => [] ];
		if ( null === $this->gsc_store ) {
			return $out;
		}
		$end_ts   = time() - ( $offset_days * 86400 );
		$start_ts = $end_ts - ( $days * 86400 );
		$rows     = $this->gsc_store->query_metrics(
			[
				'dimension_type' => 'page',
				'start_date'     => gmdate( 'Y-m-d', $start_ts ),
				'end_date'       => gmdate( 'Y-m-d', $end_ts ),
				'limit'          => 500,
			]
		);
		foreach ( $rows as $row ) {
			$pid  = (int) ( $row['post_id'] ?? 0 );
			$path = Path_Normalizer::normalize_path( (string) ( $row['page_url'] ?? '' ) );
			$m    = [
				'clicks'      => (int) ( $row['clicks'] ?? 0 ),
				'impressions' => (int) ( $row['impressions'] ?? 0 ),
				'position'    => (float) ( $row['position'] ?? 0.0 ),
			];
			if ( $pid > 0 ) {
				$out['by_id'][ $pid ] = $m;
			}
			if ( '' !== $path && '/' !== $path ) {
				$out['by_path'][ $path ] = $m;
			}
		}
		return $out;
	}

	private function count_words_fallback( object $post ): int {
		$txt   = wp_strip_all_tags( (string) ( $post->post_content ?? '' ) );
		$parts = preg_split( '/\s+/u', trim( $txt ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? count( $parts ) : 0;
	}

	private function is_utility_slug( string $slug ): bool {
		$s = strtolower( trim( $slug ) );
		return in_array( $s, [ 'cart', 'checkout', 'my-account', 'thank-you', 'privacy-policy', 'terms', 'wishlist' ], true );
	}
}
