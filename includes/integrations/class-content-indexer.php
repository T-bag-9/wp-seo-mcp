<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use DOMDocument;
use Throwable;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Content_Indexer {

	private const MAX_TOKENS_PER_POST = 80;
	private const MAX_LINKS_PER_POST  = 150;

	private const STOP_WORDS = [
		// Persian stop words
		'و', 'در', 'به', 'از', 'که', 'این', 'است', 'را', 'با', 'برای', 'آن', 'یک', 'هم', 'تا', 'یا',
		'بر', 'شد', 'شده', 'شود', 'می', 'های', 'ها', 'اما', 'اگر', 'همه', 'اینکه', 'بود', 'باشد',
		'دارد', 'دارند', 'کرد', 'کردن', 'کنید', 'می‌شود', 'می‌توان', 'می‌تواند', 'بسیار', 'خود',
		'ما', 'شما', 'آنها', 'آن‌ها', 'نیز', 'پس', 'چه', 'چرا', 'چگونه', 'هر', 'هیچ', 'فقط', 'روی',
		// English stop words
		'the', 'and', 'for', 'with', 'this', 'that', 'from', 'are', 'was', 'were', 'have', 'has',
		'had', 'not', 'but', 'you', 'your', 'our', 'can', 'will', 'all', 'one', 'about', 'into',
		'more', 'out', 'how', 'what', 'when', 'where', 'which', 'who', 'why', 'they', 'their',
	];

	public const REDIRECT_LOOP_HOPS = 255;

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private ?Redirect_Adapter_Interface $redirect_adapter;
	/** @var int[]|null */
	private ?array $excluded_ids_cache = null;

	public function __construct( Guard $guard, SEO_Adapter_Interface $adapter, ?Redirect_Adapter_Interface $redirect_adapter = null ) {
		$this->guard            = $guard;
		$this->adapter          = $adapter;
		$this->redirect_adapter = $redirect_adapter;
	}

	public function set_redirect_adapter( ?Redirect_Adapter_Interface $redirect_adapter ): void {
		$this->redirect_adapter = $redirect_adapter;
	}

	private function resolve_redirect_adapter(): ?Redirect_Adapter_Interface {
		if ( null !== $this->redirect_adapter ) {
			return $this->redirect_adapter;
		}
		if ( class_exists( Null_Redirect_Adapter::class ) ) {
			$this->redirect_adapter = Null_Redirect_Adapter::detect_active_redirect_adapter();
			return $this->redirect_adapter;
		}
		return null;
	}

	public function get_guard(): Guard {
		return $this->guard;
	}

	public function get_adapter(): SEO_Adapter_Interface {
		return $this->adapter;
	}

	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'seo_mcp_index';
	}

	public function register_hooks(): void {
		add_action( 'save_post', [ $this, 'on_save_post' ], 20, 2 );
		add_action( 'trashed_post', [ $this, 'on_delete_post' ], 20, 1 );
		add_action( 'deleted_post', [ $this, 'on_delete_post' ], 20, 1 );
	}

	/**
	 * به‌روزرسانی افزایشی و بدون ریسک هنگام ذخیره نوشته در وردپرس.
	 *
	 * @param int          $post_id
	 * @param WP_Post|null $post
	 */
	public function on_save_post( int $post_id, $post = null ): void {
		try {
			if ( $post_id <= 0 ) {
				return;
			}
			if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
				return;
			}
			if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
				return;
			}

			$post_obj = $post instanceof WP_Post ? $post : get_post( $post_id );
			if ( ! $post_obj instanceof WP_Post ) {
				return;
			}

			$allowed = $this->guard->get_allowed_post_types();
			if ( ! in_array( $post_obj->post_type, $allowed, true ) ) {
				return;
			}

			if ( 'publish' !== $post_obj->post_status || '' !== $post_obj->post_password ) {
				$this->delete_post_index( $post_id );
				return;
			}

			$this->index_post( $post_obj, false );
		} catch ( Throwable $e ) {
			// Indexing errors must never interrupt WordPress post saves.
		}
	}

	public function on_delete_post( int $post_id ): void {
		try {
			if ( $post_id > 0 ) {
				$this->delete_post_index( $post_id );
			}
		} catch ( Throwable $e ) {
			// Ignore cleanup failures.
		}
	}

	/**
	 * ایندکس کردن یک نوشته/برگه (پشتیبانی کامل از Classic، Gutenberg و Elementor Classic/Atomic).
	 *
	 * @return array{post_id: int, status: string, editor_type: string, word_count: int, outbound_count: int}
	 */
	public function index_post( WP_Post $post, bool $force = false ): array {
		$editor_type = $this->detect_editor_type( $post );
		$seo_meta    = $this->adapter->get_meta( $post->ID );
		$robots      = $this->adapter->get_robots( $post->ID );
		$is_noindex  = in_array( 'noindex', $robots, true ) ? 1 : 0;
		$focus_kw    = (string) ( $seo_meta['focus_keyword'] ?? '' );
		$canonical   = trim( (string) ( $seo_meta['canonical'] ?? '' ) );
		$title       = get_the_title( $post );
		$permalink   = (string) get_permalink( $post );
		$url_path    = self::normalize_path( $permalink );

		$canon_info = $this->classify_canonical( $canonical, $permalink, 1 === $is_noindex );
		$in_sitemap = $this->evaluate_in_sitemap( $post->ID, 1 === $is_noindex );

		$raw_el = 'elementor' === $editor_type ? (string) get_post_meta( $post->ID, '_elementor_data', true ) : '';
		$hash   = hash(
			'sha256',
			implode(
				'|',
				[
					$editor_type,
					$title,
					$url_path,
					$focus_kw,
					$canonical,
					(string) $is_noindex,
					(string) $in_sitemap,
					(string) $post->post_modified_gmt,
					'elementor' === $editor_type ? hash( 'sha256', $raw_el ) : hash( 'sha256', (string) $post->post_content ),
				]
			)
		);

		$existing = $this->get_row( $post->ID );
		if ( ! $force && null !== $existing && hash_equals( (string) ( $existing['content_hash'] ?? '' ), $hash ) ) {
			$existing_links = json_decode( (string) ( $existing['outbound_links_json'] ?? '[]' ), true );
			return [
				'post_id'        => $post->ID,
				'status'         => 'skipped_unchanged',
				'editor_type'    => $editor_type,
				'word_count'     => (int) ( $existing['word_count'] ?? 0 ),
				'outbound_count' => is_array( $existing_links ) ? count( $existing_links ) : 0,
			];
		}

		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( 'elementor' === $editor_type ) {
			$extracted = $this->extract_from_elementor( $raw_el, $site_host, $url_path );
		} else {
			$extracted = $this->extract_from_html( (string) $post->post_content, $site_host, $url_path );
		}

		$headings_text = trim( implode( ' | ', array_slice( $extracted['headings'], 0, 40 ) ) );
		$full_text     = trim( $title . ' ' . $focus_kw . ' ' . $headings_text . ' ' . $extracted['plain_text'] );
		$tokens        = self::tokenize_frequencies( $full_text, self::MAX_TOKENS_PER_POST );
		$words         = '' === trim( $extracted['plain_text'] )
			? []
			: preg_split( '/\s+/u', trim( $extracted['plain_text'] ), -1, PREG_SPLIT_NO_EMPTY );
		$word_count    = is_array( $words ) ? count( $words ) : 0;

		$front_id      = (int) get_option( 'page_on_front', 0 );
		$default_depth = ( ( $front_id > 0 && $front_id === $post->ID ) || '/' === $url_path ) ? 0 : -1;
		$click_depth   = null !== $existing && array_key_exists( 'click_depth', $existing )
			? (int) $existing['click_depth']
			: $default_depth;
		if ( 0 === $default_depth ) {
			$click_depth = 0;
		}

		$row_data = [
			'post_id'             => $post->ID,
			'post_type'           => sanitize_key( $post->post_type ),
			'editor_type'         => $editor_type,
			'url_path'            => self::utf8_substr( $url_path, 255 ),
			'title'               => self::utf8_substr( $title, 255 ),
			'focus_keyword'       => self::utf8_substr( $focus_kw, 255 ),
			'headings_text'       => $headings_text,
			'tokens_json'         => (string) wp_json_encode( $tokens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			'outbound_links_json' => (string) wp_json_encode( $extracted['outbound_links'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			'word_count'          => $word_count,
			'is_noindex'          => $is_noindex,
			'click_depth'         => $click_depth,
			'inbound_count'       => null !== $existing && array_key_exists( 'inbound_count', $existing ) ? (int) $existing['inbound_count'] : 0,
			'canonical_state'     => $canon_info['state'],
			'canonical_target'    => self::utf8_substr( $canon_info['target'], 255 ),
			'redirect_hops'       => null !== $existing && array_key_exists( 'redirect_hops', $existing ) ? (int) $existing['redirect_hops'] : 0,
			'in_sitemap'          => $in_sitemap,
			'content_hash'        => $hash,
			'indexed_at'          => current_time( 'mysql' ),
		];

		$this->upsert_row( $post->ID, $row_data, null !== $existing );

		return [
			'post_id'        => $post->ID,
			'status'         => null !== $existing ? 'updated' : 'indexed',
			'editor_type'    => $editor_type,
			'word_count'     => $word_count,
			'outbound_count' => count( $extracted['outbound_links'] ),
		];
	}

	/**
	 * ایندکس دسته‌ای با Cursor و بودجه زمانی مناسب هاست اشتراکی.
	 */
	public function index_batch( int $cursor = 1, int $batch_size = 20, bool $force = false, float $time_budget_sec = 8.0 ): array {
		$page       = max( 1, $cursor );
		$batch_size = max( 1, min( 40, $batch_size ) );
		$started_at = microtime( true );
		$this->excluded_ids_cache = null;

		$query = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => $batch_size,
				'paged'          => $page,
				'has_password'   => false,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => false,
			]
		);

		$indexed       = 0;
		$updated       = 0;
		$skipped       = 0;
		$stopped_early = false;

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stopped_early = true;
				break;
			}

			$res = $this->index_post( $post, $force );
			if ( 'indexed' === $res['status'] ) {
				$indexed++;
			} elseif ( 'updated' === $res['status'] ) {
				$updated++;
			} else {
				$skipped++;
			}
		}

		$total_pages = max( 1, (int) $query->max_num_pages );
		$has_more    = $stopped_early || $page < $total_pages;

		return [
			'cursor_processed' => $page,
			'next_cursor'      => $has_more ? ( $stopped_early ? $page : $page + 1 ) : null,
			'completed'        => ! $has_more,
			'stopped_early'    => $stopped_early,
			'batch_indexed'    => $indexed,
			'batch_updated'    => $updated,
			'batch_skipped'    => $skipped,
			'total_published'  => (int) $query->found_posts,
			'total_pages'      => $total_pages,
			'elapsed_ms'       => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
		];
	}

	public function get_index_status(): array {
		global $wpdb;

		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT editor_type, COUNT(*) AS cnt, MAX(indexed_at) AS last_indexed_at FROM {$table} GROUP BY editor_type",
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		$rows = is_array( $rows ) ? $rows : [];

		$q = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'has_password'   => false,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			]
		);

		$editors = [
			'classic'   => 0,
			'gutenberg' => 0,
			'elementor' => 0,
		];
		$last_indexed  = '';
		$indexed_total = 0;

		foreach ( $rows as $r ) {
			$cnt            = (int) ( $r['cnt'] ?? 0 );
			$indexed_total += $cnt;
			$ed             = (string) ( $r['editor_type'] ?? 'classic' );
			if ( isset( $editors[ $ed ] ) ) {
				$editors[ $ed ] += $cnt;
			}
			$at = (string) ( $r['last_indexed_at'] ?? '' );
			if ( $at > $last_indexed ) {
				$last_indexed = $at;
			}
		}

		$published_total = (int) $q->found_posts;

		return [
			'indexed_posts'    => $indexed_total,
			'published_posts'  => $published_total,
			'coverage_percent' => $published_total > 0 ? min( 100.0, round( ( $indexed_total / $published_total ) * 100, 1 ) ) : 100.0,
			'editors'          => $editors,
			'last_indexed_at'  => $last_indexed,
		];
	}

	public function get_row( int $post_id ): ?array {
		global $wpdb;
		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		return is_array( $row ) ? $row : null;
	}

	private const ALLOWED_INDEX_COLUMNS = [
		'post_id',
		'post_type',
		'editor_type',
		'url_path',
		'title',
		'focus_keyword',
		'headings_text',
		'tokens_json',
		'outbound_links_json',
		'word_count',
		'is_noindex',
		'click_depth',
		'inbound_count',
		'canonical_state',
		'canonical_target',
		'redirect_hops',
		'in_sitemap',
		'content_hash',
		'indexed_at',
	];

	/**
	 * Cursor-based, column-projected streaming helper for seo_mcp_index.
	 *
	 * @param string[] $columns
	 * @return array<int, array<string, mixed>>
	 */
	public function stream_indexed_rows( array $columns, int $after_post_id = 0, int $batch_size = 500 ): array {
		global $wpdb;
		$table         = $this->get_table_name();
		$after_post_id = max( 0, $after_post_id );
		$batch_size    = max( 1, min( 1000, $batch_size ) );

		$safe = [];
		foreach ( $columns as $col ) {
			$c = sanitize_key( (string) $col );
			if ( in_array( $c, self::ALLOWED_INDEX_COLUMNS, true ) ) {
				$safe[] = $c;
			}
		}
		if ( empty( $safe ) ) {
			$safe = [ 'post_id' ];
		}
		$safe_cols = implode( ', ', array_values( array_unique( $safe ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$safe_cols} FROM {$table} WHERE post_id > %d ORDER BY post_id ASC LIMIT %d",
				$after_post_id,
				$batch_size
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		return is_array( $rows ) ? $rows : [];
	}

	public function get_all_indexed_rows( int $limit = 300 ): array {
		global $wpdb;
		$table = $this->get_table_name();
		$limit = max( 1, min( 1000, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY post_id DESC LIMIT %d", $limit ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		return is_array( $rows ) ? $rows : [];
	}

	public function count_inbound_links( int $target_post_id, string $target_path = '' ): int {
		$target_row = $this->get_row( $target_post_id );
		if ( is_array( $target_row ) && (int) ( $target_row['inbound_count'] ?? 0 ) > 0 ) {
			return (int) $target_row['inbound_count'];
		}

		$norm_target = '' !== $target_path
			? Path_Normalizer::normalize_path( $target_path )
			: Path_Normalizer::normalize_path( (string) get_permalink( $target_post_id ) );
		if ( '' === $norm_target ) {
			return 0;
		}

		$count   = 0;
		$last_id = 0;
		$scanned = 0;
		while ( $scanned < 5000 ) {
			$batch = $this->stream_indexed_rows( [ 'post_id', 'outbound_links_json' ], $last_id, 500 );
			if ( empty( $batch ) ) {
				break;
			}
			foreach ( $batch as $row ) {
				$pid     = (int) ( $row['post_id'] ?? 0 );
				$last_id = max( $last_id, $pid );
				$scanned++;
				if ( $pid === $target_post_id ) {
					continue;
				}
				$links = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
				if ( ! is_array( $links ) ) {
					continue;
				}
				foreach ( $links as $lnk ) {
					$raw_path = is_array( $lnk ) ? (string) ( $lnk['path'] ?? '' ) : (string) $lnk;
					if ( '' !== $raw_path && Path_Normalizer::normalize_path( $raw_path ) === $norm_target ) {
						$count++;
						break;
					}
				}
			}
			if ( count( $batch ) < 500 ) {
				break;
			}
		}

		return $count;
	}

	public function delete_post_index( int $post_id ): void {
		global $wpdb;
		$wpdb->delete( $this->get_table_name(), [ 'post_id' => $post_id ], [ '%d' ] );
	}

	/**
	 * خزنده هیبریدی دیتابیس و محاسبه گراف معماری سایت (BFS click_depth، زنجیره ریدایرکت، کنونیکال و نقشه سایت).
	 * اجرای ۱۰۰٪ داخل دیتابیس/حافظه بدون HTTP Loopback و با بودجه زمانی ۸ ثانیه‌ای مناسب هاست اشتراکی.
	 *
	 * @param array<string, mixed> $options Optional: max_nodes (int), deep_threshold (int), root_post_id (int), sitemap_urls (string[]), persist (bool), time_budget_sec (float).
	 * @return array<string, mixed>
	 */
	public function rebuild_architecture_graph( array $options = [] ): array {
		$started_at      = microtime( true );
		$max_nodes       = max( 10, min( 5000, (int) ( $options['max_nodes'] ?? 1500 ) ) );
		$deep_threshold  = max( 2, min( 10, (int) ( $options['deep_threshold'] ?? 4 ) ) );
		$root_post_id    = max( 0, (int) ( $options['root_post_id'] ?? 0 ) );
		$persist         = ! array_key_exists( 'persist', $options ) || ! empty( $options['persist'] );
		$time_budget_sec = max( 1.0, min( 20.0, (float) ( $options['time_budget_sec'] ?? 8.0 ) ) );
		$sitemap_urls    = isset( $options['sitemap_urls'] ) && is_array( $options['sitemap_urls'] ) ? $options['sitemap_urls'] : null;

		$graph_cols = [
			'post_id',
			'post_type',
			'editor_type',
			'url_path',
			'title',
			'is_noindex',
			'canonical_state',
			'canonical_target',
			'outbound_links_json',
			'click_depth',
			'inbound_count',
			'redirect_hops',
			'in_sitemap',
		];
		$rows                 = [];
		$last_id              = 0;
		$stream_stopped_early = false;
		while ( count( $rows ) < $max_nodes ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$stream_stopped_early = true;
				break;
			}
			$chunk_size = min( 500, $max_nodes - count( $rows ) );
			$batch      = $this->stream_indexed_rows( $graph_cols, $last_id, $chunk_size );
			if ( empty( $batch ) ) {
				break;
			}
			foreach ( $batch as $brow ) {
				$rows[]  = $brow;
				$last_id = max( $last_id, (int) ( $brow['post_id'] ?? 0 ) );
			}
			if ( count( $batch ) < $chunk_size ) {
				break;
			}
		}
		if ( empty( $rows ) ) {
			return [
				'total_nodes'                 => 0,
				'reachable_count'             => 0,
				'unreachable_count'           => 0,
				'orphan_count'                => 0,
				'deep_pages_count'            => 0,
				'deep_threshold'              => $deep_threshold,
				'max_depth'                   => -1,
				'depth_distribution'          => [],
				'canonical_conflicts_count'   => 0,
				'redirected_live_pages_count' => 0,
				'redirect_chains_count'       => 0,
				'redirect_loops_count'        => 0,
				'links_to_redirects_count'    => 0,
				'sitemap_excluded_count'      => 0,
				'root_strategy'               => 'empty_index',
				'root_post_ids'               => [],
				'updated_rows'                => 0,
				'stopped_early'               => false,
				'elapsed_ms'                  => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
				'nodes'                       => [],
				'links_to_redirects'          => [],
			];
		}

		// ۱. ساخت نگاشت مسیر -> شناسه و گراف همسایگی.
		$path_map      = [];
		$nodes         = [];
		$redirect_map  = $this->build_redirect_path_map();
		$sitemap_paths = null;
		if ( null !== $sitemap_urls ) {
			$sitemap_paths = [];
			foreach ( $sitemap_urls as $su ) {
				if ( is_string( $su ) && '' !== trim( $su ) ) {
					$sitemap_paths[ self::normalize_path( $su ) ] = true;
				}
			}
		}

		$this->excluded_ids_cache = null;
		foreach ( $rows as $row ) {
			$pid = (int) ( $row['post_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$norm_path = self::normalize_path( (string) ( $row['url_path'] ?? '/' ) );
			$is_noind  = ! empty( $row['is_noindex'] );

			$path_map[ $norm_path ] = $pid;

			$hop_info = $this->trace_redirect_hops( $norm_path, $redirect_map );
			$in_smap  = null !== $sitemap_paths
				? ( isset( $sitemap_paths[ $norm_path ] ) ? 1 : 0 )
				: $this->evaluate_in_sitemap( $pid, $is_noind );

			$nodes[ $pid ] = [
				'post_id'          => $pid,
				'post_type'        => (string) ( $row['post_type'] ?? 'post' ),
				'editor_type'      => (string) ( $row['editor_type'] ?? 'classic' ),
				'url_path'         => $norm_path,
				'title'            => (string) ( $row['title'] ?? '' ),
				'is_noindex'       => $is_noind,
				'canonical_state'  => (string) ( $row['canonical_state'] ?? 'self' ),
				'canonical_target' => (string) ( $row['canonical_target'] ?? '' ),
				'redirect_hops'    => $hop_info['hops'],
				'redirect_final'   => $hop_info['final_path'],
				'in_sitemap'       => $in_smap,
				'click_depth'      => -1,
				'inbound_count'    => 0,
				'outbound_ids'     => [],
				'outbound_count'   => 0,
				'_raw'             => $row,
			];
		}

		// ۲. استخراج یال‌های داخلی + تشخیص لینک‌های داخلی به URLهای ریدایرکت‌شده.
		$links_to_redirects = [];
		foreach ( $nodes as $pid => $node ) {
			$raw_links = json_decode( (string) ( $node['_raw']['outbound_links_json'] ?? '[]' ), true );
			if ( ! is_array( $raw_links ) ) {
				continue;
			}
			$targets = [];
			foreach ( $raw_links as $lnk ) {
				$raw_path = is_array( $lnk ) ? (string) ( $lnk['path'] ?? '' ) : (string) $lnk;
				if ( '' === $raw_path ) {
					continue;
				}
				$norm = self::normalize_path( $raw_path );
				if ( isset( $redirect_map[ $norm ] ) ) {
					$r_info = $this->trace_redirect_hops( $norm, $redirect_map );
					if ( count( $links_to_redirects ) < 100 ) {
						$links_to_redirects[] = [
							'source_post_id' => $pid,
							'source_path'    => $node['url_path'],
							'linked_path'    => $norm,
							'final_target'   => $r_info['final_path'],
							'hops'           => $r_info['hops'],
						];
					}
				}
				if ( isset( $path_map[ $norm ] ) && $path_map[ $norm ] !== $pid ) {
					$targets[ $path_map[ $norm ] ] = true;
				}
			}
			$target_ids                       = array_keys( $targets );
			$nodes[ $pid ]['outbound_ids']    = $target_ids;
			$nodes[ $pid ]['outbound_count']  = count( $target_ids );
			foreach ( $target_ids as $tid ) {
				if ( isset( $nodes[ $tid ] ) ) {
					$nodes[ $tid ]['inbound_count']++;
				}
			}
		}

		// ۳. تعیین گره‌های ریشه (Root Seeds) و اجرای BFS برای محاسبه کوتاه‌ترین click_depth.
		$seed_info     = $this->resolve_bfs_roots( $nodes, $path_map, $root_post_id );
		$root_strategy = $seed_info['strategy'];
		$root_seeds    = $seed_info['seeds'];

		$queue = [];
		foreach ( $root_seeds as $seed_pid => $init_depth ) {
			if ( isset( $nodes[ $seed_pid ] ) ) {
				$nodes[ $seed_pid ]['click_depth'] = (int) $init_depth;
				$queue[]                           = [ $seed_pid, (int) $init_depth ];
			}
		}

		$q_head = 0;
		while ( $q_head < count( $queue ) ) {
			[ $curr_pid, $curr_depth ] = $queue[ $q_head++ ];
			foreach ( $nodes[ $curr_pid ]['outbound_ids'] as $next_pid ) {
				if ( ! isset( $nodes[ $next_pid ] ) ) {
					continue;
				}
				$next_depth = $curr_depth + 1;
				if ( -1 === $nodes[ $next_pid ]['click_depth'] || $next_depth < $nodes[ $next_pid ]['click_depth'] ) {
					$nodes[ $next_pid ]['click_depth'] = $next_depth;
					$queue[]                           = [ $next_pid, $next_depth ];
				}
			}
		}

		// ۴. ذخیره‌سازی زمان‌بندی‌شده ستون‌های گراف در دیتابیس (فقط ردیف‌های تغییریافته).
		global $wpdb;
		$table         = $this->get_table_name();
		$updated_rows  = 0;
		$stopped_early = $stream_stopped_early;

		$reachable_count             = 0;
		$unreachable_count           = 0;
		$orphan_count                = 0;
		$deep_pages_count            = 0;
		$max_depth                   = -1;
		$depth_distribution          = [];
		$canonical_conflicts_count   = 0;
		$redirected_live_pages_count = 0;
		$redirect_chains_count       = 0;
		$redirect_loops_count        = 0;
		$sitemap_excluded_count      = 0;

		foreach ( $nodes as $pid => $node ) {
			$d = (int) $node['click_depth'];
			if ( $d >= 0 ) {
				$reachable_count++;
				if ( $d > $max_depth ) {
					$max_depth = $d;
				}
				$dk = (string) $d;
				$depth_distribution[ $dk ] = ( $depth_distribution[ $dk ] ?? 0 ) + 1;
				if ( $d >= $deep_threshold ) {
					$deep_pages_count++;
				}
			} else {
				$unreachable_count++;
				$depth_distribution['unreachable'] = ( $depth_distribution['unreachable'] ?? 0 ) + 1;
			}

			if ( 0 === (int) $node['inbound_count'] && 0 !== $d ) {
				$orphan_count++;
			}
			if ( 'self' !== $node['canonical_state'] ) {
				$canonical_conflicts_count++;
			}
			if ( $node['redirect_hops'] === self::REDIRECT_LOOP_HOPS ) {
				$redirect_loops_count++;
				$redirected_live_pages_count++;
			} elseif ( $node['redirect_hops'] >= 2 ) {
				$redirect_chains_count++;
				$redirected_live_pages_count++;
			} elseif ( 1 === $node['redirect_hops'] ) {
				$redirected_live_pages_count++;
			}
			if ( 0 === (int) $node['in_sitemap'] ) {
				$sitemap_excluded_count++;
			}

			if ( $persist && ! $stopped_early ) {
				if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
					$stopped_early = true;
				} else {
					$raw     = $node['_raw'];
					$changed = ( (int) ( $raw['click_depth'] ?? -1 ) !== $d )
						|| ( (int) ( $raw['inbound_count'] ?? 0 ) !== (int) $node['inbound_count'] )
						|| ( (int) ( $raw['redirect_hops'] ?? 0 ) !== (int) $node['redirect_hops'] )
						|| ( (int) ( $raw['in_sitemap'] ?? 1 ) !== (int) $node['in_sitemap'] );
					if ( $changed ) {
						$wpdb->update(
							$table,
							[
								'click_depth'   => $d,
								'inbound_count' => (int) $node['inbound_count'],
								'redirect_hops' => (int) $node['redirect_hops'],
								'in_sitemap'    => (int) $node['in_sitemap'],
							],
							[ 'post_id' => $pid ]
						);
						$updated_rows++;
					}
				}
			}

			unset( $nodes[ $pid ]['_raw'] );
		}

		return [
			'total_nodes'                 => count( $nodes ),
			'reachable_count'             => $reachable_count,
			'unreachable_count'           => $unreachable_count,
			'orphan_count'                => $orphan_count,
			'deep_pages_count'            => $deep_pages_count,
			'deep_threshold'              => $deep_threshold,
			'max_depth'                   => $max_depth,
			'depth_distribution'          => $depth_distribution,
			'canonical_conflicts_count'   => $canonical_conflicts_count,
			'redirected_live_pages_count' => $redirected_live_pages_count,
			'redirect_chains_count'       => $redirect_chains_count,
			'redirect_loops_count'        => $redirect_loops_count,
			'links_to_redirects_count'    => count( $links_to_redirects ),
			'sitemap_excluded_count'      => $sitemap_excluded_count,
			'root_strategy'               => $root_strategy,
			'root_post_ids'               => array_keys( $root_seeds ),
			'updated_rows'                => $updated_rows,
			'stopped_early'               => $stopped_early,
			'elapsed_ms'                  => (int) round( ( microtime( true ) - $started_at ) * 1000 ),
			'nodes'                       => $nodes,
			'links_to_redirects'          => $links_to_redirects,
		];
	}

	/**
	 * دریافت سریع متادیتای معماری یک صفحه از ایندکس (برای Preflight و Diagnose).
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_post_architecture( int $post_id ): ?array {
		$row = $this->get_row( $post_id );
		if ( null === $row ) {
			return null;
		}
		$out = json_decode( (string) ( $row['outbound_links_json'] ?? '[]' ), true );
		return [
			'post_id'          => $post_id,
			'url_path'         => (string) ( $row['url_path'] ?? '/' ),
			'click_depth'      => array_key_exists( 'click_depth', $row ) ? (int) $row['click_depth'] : -1,
			'inbound_count'    => array_key_exists( 'inbound_count', $row ) ? (int) $row['inbound_count'] : 0,
			'outbound_count'   => is_array( $out ) ? count( $out ) : 0,
			'canonical_state'  => (string) ( $row['canonical_state'] ?? 'self' ),
			'canonical_target' => (string) ( $row['canonical_target'] ?? '' ),
			'redirect_hops'    => array_key_exists( 'redirect_hops', $row ) ? (int) $row['redirect_hops'] : 0,
			'in_sitemap'       => array_key_exists( 'in_sitemap', $row ) ? ( 1 === (int) $row['in_sitemap'] ) : true,
			'is_noindex'       => ! empty( $row['is_noindex'] ),
		];
	}

	/**
	 * @return array{state: string, target: string}
	 */
	private function classify_canonical( string $canonical, string $permalink, bool $is_noindex ): array {
		if ( '' === $canonical ) {
			return [ 'state' => 'self', 'target' => '' ];
		}
		$norm_can  = Path_Normalizer::normalize_url( $canonical );
		$norm_self = Path_Normalizer::normalize_url( $permalink );
		if ( $is_noindex ) {
			return [ 'state' => 'conflict_noindex', 'target' => $norm_can ];
		}
		if ( $norm_can === $norm_self ) {
			return [ 'state' => 'self', 'target' => '' ];
		}
		if ( Path_Normalizer::is_same_site_internal_url( $canonical ) ) {
			return [ 'state' => 'custom_same_site', 'target' => self::normalize_path( $canonical ) ];
		}
		return [ 'state' => 'custom_external', 'target' => $canonical ];
	}

	private function evaluate_in_sitemap( int $post_id, bool $is_noindex ): int {
		if ( null === $this->excluded_ids_cache ) {
			$this->excluded_ids_cache = array_map( 'intval', $this->adapter->get_sitemap_excluded_post_ids() );
		}
		if ( in_array( $post_id, $this->excluded_ids_cache, true ) ) {
			return 0;
		}
		$caps = $this->adapter->get_capabilities();
		if ( $is_noindex && empty( $caps['sitemap_exclusions'] ) ) {
			return 0;
		}
		return 1;
	}

	/**
	 * @return array<string, string> Normalized source_path => target_path (or external URL)
	 */
	private function build_redirect_path_map(): array {
		$redir = $this->resolve_redirect_adapter();
		if ( null === $redir || ! $redir->supports_redirects() ) {
			return [];
		}
		$rules = $redir->get_active_redirects( 500 );
		$map   = [];
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$target_raw = trim( (string) ( $rule['url_to'] ?? '' ) );
			if ( '' === $target_raw ) {
				continue;
			}
			$target_norm = Path_Normalizer::is_same_site_internal_url( $target_raw )
				? self::normalize_path( $target_raw )
				: $target_raw;
			$patterns    = isset( $rule['patterns'] ) && is_array( $rule['patterns'] ) ? $rule['patterns'] : [];
			foreach ( $patterns as $pat ) {
				$src_raw = trim( (string) $pat );
				if ( '' === $src_raw ) {
					continue;
				}
				$src_norm = self::normalize_path( $src_raw );
				if ( '' !== $src_norm && ! isset( $map[ $src_norm ] ) ) {
					$map[ $src_norm ] = $target_norm;
				}
			}
		}
		return $map;
	}

	/**
	 * @param array<string, string> $redirect_map
	 * @return array{hops: int, final_path: string}
	 */
	private function trace_redirect_hops( string $start_path, array $redirect_map ): array {
		if ( ! isset( $redirect_map[ $start_path ] ) ) {
			return [ 'hops' => 0, 'final_path' => $start_path ];
		}
		$visited = [ $start_path => true ];
		$curr    = $start_path;
		$hops    = 0;

		while ( isset( $redirect_map[ $curr ] ) && $hops < 6 ) {
			$next = $redirect_map[ $curr ];
			$hops++;
			if ( isset( $visited[ $next ] ) ) {
				return [ 'hops' => self::REDIRECT_LOOP_HOPS, 'final_path' => $next ];
			}
			$visited[ $next ] = true;
			$curr             = $next;
			if ( 0 !== strpos( $curr, '/' ) ) {
				break;
			}
		}

		return [ 'hops' => $hops, 'final_path' => $curr ];
	}

	/**
	 * تعیین ریشه‌های BFS برای محاسبه عمق کلیک از صفحه اصلی سایت.
	 *
	 * @param array<int, array<string, mixed>> $nodes
	 * @param array<string, int>               $path_map
	 * @return array{strategy: string, seeds: array<int, int>}
	 */
	private function resolve_bfs_roots( array $nodes, array $path_map, int $root_post_id ): array {
		if ( $root_post_id > 0 && isset( $nodes[ $root_post_id ] ) ) {
			return [ 'strategy' => 'custom_root', 'seeds' => [ $root_post_id => 0 ] ];
		}

		$front_id = (int) get_option( 'page_on_front', 0 );
		if ( $front_id > 0 && isset( $nodes[ $front_id ] ) ) {
			return [ 'strategy' => 'static_front_page', 'seeds' => [ $front_id => 0 ] ];
		}

		if ( isset( $path_map['/'] ) && isset( $nodes[ $path_map['/'] ] ) ) {
			return [ 'strategy' => 'root_path', 'seeds' => [ $path_map['/'] => 0 ] ];
		}

		$per_page = max( 1, min( 20, (int) get_option( 'posts_per_page', 10 ) ) );
		$post_ids = [];
		foreach ( $nodes as $pid => $node ) {
			if ( 'post' === ( $node['post_type'] ?? '' ) && empty( $node['is_noindex'] ) ) {
				$post_ids[] = $pid;
			}
		}
		rsort( $post_ids );
		if ( ! empty( $post_ids ) ) {
			$seeds = [];
			foreach ( array_slice( $post_ids, 0, $per_page ) as $spid ) {
				$seeds[ $spid ] = 1;
			}
			return [ 'strategy' => 'latest_posts_blog_home', 'seeds' => $seeds ];
		}

		$best_pid = 0;
		$best_out = -1;
		foreach ( $nodes as $pid => $node ) {
			if ( (int) $node['outbound_count'] > $best_out ) {
				$best_out = (int) $node['outbound_count'];
				$best_pid = $pid;
			}
		}
		return [
			'strategy' => 'highest_outdegree_hub',
			'seeds'    => $best_pid > 0 ? [ $best_pid => 0 ] : [],
		];
	}

	private function upsert_row( int $post_id, array $data, bool $exists ): void {
		global $wpdb;
		$table = $this->get_table_name();

		if ( $exists ) {
			unset( $data['post_id'] );
			$wpdb->update( $table, $data, [ 'post_id' => $post_id ] );
		} else {
			$wpdb->insert( $table, $data );
		}
	}

	private function detect_editor_type( WP_Post $post ): string {
		$el_mode = (string) get_post_meta( $post->ID, '_elementor_edit_mode', true );
		$el_data = (string) get_post_meta( $post->ID, '_elementor_data', true );
		if ( 'builder' === $el_mode && '' !== trim( $el_data ) ) {
			return 'elementor';
		}
		if ( false !== strpos( (string) $post->post_content, '<!-- wp:' ) ) {
			return 'gutenberg';
		}
		return 'classic';
	}

	/**
	 * @return array{headings: string[], plain_text: string, outbound_links: array<int, array{path: string, anchor: string}>}
	 */
	private function extract_from_elementor( string $raw_json, string $site_host, string $self_path ): array {
		$elements = json_decode( $raw_json, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) ) {
			return [ 'headings' => [], 'plain_text' => '', 'outbound_links' => [] ];
		}

		$headings   = [];
		$text_parts = [];
		$links_map  = [];

		$this->walk_elementor_for_index( $elements, $site_host, $self_path, $headings, $text_parts, $links_map );

		return [
			'headings'       => $headings,
			'plain_text'     => trim( preg_replace( '/\s+/u', ' ', implode( ' ', $text_parts ) ) ?? '' ),
			'outbound_links' => array_slice( array_values( $links_map ), 0, self::MAX_LINKS_PER_POST ),
		];
	}

	private function walk_elementor_for_index(
		array $elements,
		string $site_host,
		string $self_path,
		array &$headings,
		array &$text_parts,
		array &$links_map
	): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}

			$el_type     = (string) ( $el['elType'] ?? '' );
			$widget_type = in_array( $el_type, Elementor_V2_Service::ATOMIC_TEXT_WIDGETS, true )
				? $el_type
				: (string) ( $el['widgetType'] ?? '' );
			$settings    = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];

			if ( '' !== $widget_type ) {
				// ۱. متن‌ها و هدینگ‌ها
				if ( in_array( $widget_type, [ 'heading', 'wd_title', 'e-heading' ], true ) ) {
					$txt = $this->unwrap_text_value( $settings['title'] ?? '' );
					$txt = trim( wp_strip_all_tags( $txt ) );
					if ( '' !== $txt ) {
						$headings[]   = $txt;
						$text_parts[] = $txt;
					}
				} elseif ( in_array( $widget_type, [ 'text-editor', 'e-paragraph' ], true ) ) {
					$raw_html = $this->unwrap_text_value( $settings['editor'] ?? $settings['paragraph'] ?? $settings['title'] ?? '' );
					if ( '' !== trim( $raw_html ) ) {
						$sub = $this->extract_from_html( $raw_html, $site_host, $self_path );
						foreach ( $sub['headings'] as $h ) {
							$headings[] = $h;
						}
						if ( '' !== $sub['plain_text'] ) {
							$text_parts[] = $sub['plain_text'];
						}
						foreach ( $sub['outbound_links'] as $lnk ) {
							$links_map[ $lnk['path'] ] = $lnk;
						}
					}
				} elseif ( in_array( $widget_type, [ 'button', 'e-button' ], true ) ) {
					$txt = trim( wp_strip_all_tags( $this->unwrap_text_value( $settings['text'] ?? $settings['title'] ?? '' ) ) );
					if ( '' !== $txt ) {
						$text_parts[] = $txt;
					}
				} elseif ( in_array( $widget_type, [ 'icon-box', 'image-box' ], true ) ) {
					$t = trim( wp_strip_all_tags( (string) ( $settings['title_text'] ?? '' ) ) );
					$d = trim( wp_strip_all_tags( (string) ( $settings['description_text'] ?? '' ) ) );
					if ( '' !== $t ) {
						$headings[]   = $t;
						$text_parts[] = $t;
					}
					if ( '' !== $d ) {
						$text_parts[] = $d;
					}
				}

				// ۲. لینک‌های مستقیم ویجت (کلاسیک و اتمیک V4)
				$widget_url    = '';
				$widget_anchor = trim(
					wp_strip_all_tags(
						$this->unwrap_text_value( $settings['text'] ?? $settings['title'] ?? $settings['title_text'] ?? '' )
					)
				);

				if ( ! empty( $settings['link']['url'] ) && is_string( $settings['link']['url'] ) ) {
					$widget_url = $settings['link']['url'];
				} elseif (
					isset( $settings['link']['value']['destination']['$$type'] )
					&& 'url' === (string) $settings['link']['value']['destination']['$$type']
					&& ! empty( $settings['link']['value']['destination']['value'] )
					&& is_string( $settings['link']['value']['destination']['value'] )
				) {
					$widget_url = $settings['link']['value']['destination']['value'];
				}

				if ( '' !== $widget_url ) {
					$this->record_internal_link( $widget_url, $widget_anchor, $site_host, $self_path, $links_map );
				}
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->walk_elementor_for_index( $el['elements'], $site_host, $self_path, $headings, $text_parts, $links_map );
			}
		}
	}

	/**
	 * @return array{headings: string[], plain_text: string, outbound_links: array<int, array{path: string, anchor: string}>}
	 */
	private function extract_from_html( string $raw_html, string $site_host, string $self_path ): array {
		$headings  = [];
		$links_map = [];

		if ( '' !== trim( $raw_html ) && class_exists( 'DOMDocument' ) ) {
			$dom      = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $raw_html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			foreach ( [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ] as $tag ) {
				foreach ( $dom->getElementsByTagName( $tag ) as $node ) {
					$txt = trim( preg_replace( '/\s+/u', ' ', $node->textContent ) ?? '' );
					if ( '' !== $txt ) {
						$headings[] = $txt;
					}
				}
			}

			foreach ( $dom->getElementsByTagName( 'a' ) as $anchor ) {
				$href = trim( (string) $anchor->getAttribute( 'href' ) );
				$text = trim( preg_replace( '/\s+/u', ' ', $anchor->textContent ) ?? '' );
				$this->record_internal_link( $href, $text, $site_host, $self_path, $links_map );
			}
		}

		$plain = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $raw_html ) ) ) ?? '' );

		return [
			'headings'       => $headings,
			'plain_text'     => $plain,
			'outbound_links' => array_slice( array_values( $links_map ), 0, self::MAX_LINKS_PER_POST ),
		];
	}

	private function record_internal_link(
		string $href,
		string $anchor,
		string $site_host,
		string $self_path,
		array &$links_map
	): void {
		$href = trim( $href );
		if (
			'' === $href
			|| '#' === $href[0]
			|| 0 === stripos( $href, 'mailto:' )
			|| 0 === stripos( $href, 'tel:' )
			|| 0 === stripos( $href, 'javascript:' )
			|| 0 === stripos( $href, 'data:' )
		) {
			return;
		}

		$link_host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
		if ( '' !== $link_host && $link_host !== $site_host ) {
			return;
		}

		$path = self::normalize_path( $href );
		if ( '' === $path || $path === $self_path ) {
			return;
		}

		if ( ! isset( $links_map[ $path ] ) || ( '' === $links_map[ $path ]['anchor'] && '' !== $anchor ) ) {
			$links_map[ $path ] = [
				'path'   => $path,
				'anchor' => self::utf8_substr( $anchor, 140 ),
			];
		}
	}

	/**
	 * @param mixed $val
	 */
	private function unwrap_text_value( $val ): string {
		if ( is_string( $val ) || is_numeric( $val ) ) {
			return (string) $val;
		}
		if ( is_array( $val ) ) {
			if ( isset( $val['value']['content']['value'] ) && is_string( $val['value']['content']['value'] ) ) {
				return $val['value']['content']['value'];
			}
			if ( array_key_exists( 'value', $val ) ) {
				return $this->unwrap_text_value( $val['value'] );
			}
		}
		return '';
	}

	/**
	 * نرمال‌سازی فارسی/انگلیسی و محاسبه فراوانی توکن‌های کلیدی برای امتیازدهی BM25.
	 *
	 * @return array<string, int>
	 */
	public static function tokenize_frequencies( string $text, int $max_tokens = self::MAX_TOKENS_PER_POST ): array {
		$normalized = self::normalize_persian_and_latin( $text );
		$parts      = preg_split( '/[^\p{L}\p{N}\x{200C}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return [];
		}

		$stop   = array_flip( self::STOP_WORDS );
		$counts = [];

		foreach ( $parts as $raw_tok ) {
			$tok = (string) preg_replace( '/^\x{200C}+|\x{200C}+$/u', '', $raw_tok );
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $tok, 'UTF-8' ) : strlen( $tok );
			if ( $len < 2 || isset( $stop[ $tok ] ) || ctype_digit( $tok ) ) {
				continue;
			}
			$counts[ $tok ] = ( $counts[ $tok ] ?? 0 ) + 1;
		}

		arsort( $counts );
		return array_slice( $counts, 0, $max_tokens, true );
	}

	public static function normalize_persian_and_latin( string $text ): string {
		return Path_Normalizer::normalize_persian_and_latin( $text );
	}

	public static function normalize_path( string $url ): string {
		return Path_Normalizer::normalize_path( $url );
	}

	private static function utf8_substr( string $str, int $max ): string {
		return Path_Normalizer::utf8_substr( $str, $max );
	}
}
