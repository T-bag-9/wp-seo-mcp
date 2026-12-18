<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Integrations;

use WP_Error;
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
 * Deterministic SEO Regression & Release Guard Service.
 *
 * Extracted from Tool_Site_Health to break monolith coupling, backed by Snapshot_Store
 * (with transparent legacy option fallback), and verifies every baselined post directly
 * by ID so newly published posts never cause false-positive missing_posts regressions.
 */
class Regression_Guard_Service {

	private Guard $guard;
	private SEO_Adapter_Interface $adapter;
	private Snapshot_Store $snapshots;

	public function __construct(
		Guard $guard,
		SEO_Adapter_Interface $adapter,
		?Snapshot_Store $snapshots = null
	) {
		$this->guard     = $guard;
		$this->adapter   = $adapter;
		$this->snapshots = $snapshots ?? new Snapshot_Store();
	}

	/**
	 * Capture or verify SEO invariants against a named baseline snapshot.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	public function run( array $args ) {
		$guard_mode = isset( $args['guard_mode'] ) ? sanitize_key( (string) $args['guard_mode'] ) : 'snapshot';
		if ( ! in_array( $guard_mode, [ 'snapshot', 'verify' ], true ) ) {
			$guard_mode = 'snapshot';
		}

		$snapshot_id = isset( $args['snapshot_id'] ) && is_string( $args['snapshot_id'] ) && '' !== trim( $args['snapshot_id'] )
			? sanitize_key( $args['snapshot_id'] )
			: 'latest';
		$limit       = max( 1, min( 200, (int) ( $args['limit'] ?? 50 ) ) );

		if ( 'snapshot' === $guard_mode ) {
			$current = $this->capture_invariants( $limit );
			$storage = $this->persist_baseline( $snapshot_id, $current );

			return [
				'action'          => 'regression_guard',
				'guard_mode'      => 'snapshot',
				'snapshot_id'     => $snapshot_id,
				'storage'         => $storage,
				'captured_at'     => $current['captured_at'],
				'posts_captured'  => count( $current['posts'] ),
				'blog_public'     => $current['blog_public'],
				'duplicate_slugs' => count( $current['duplicate_slugs'] ),
			];
		}

		$baseline = $this->load_baseline( $snapshot_id );
		if ( ! is_array( $baseline ) || ! isset( $baseline['posts'] ) || ! is_array( $baseline['posts'] ) ) {
			return new WP_Error(
				'mcp_snapshot_not_found',
				sprintf( 'Regression baseline snapshot "%s" not found. Run regression_guard with guard_mode="snapshot" first.', $snapshot_id )
			);
		}

		$current_blog_public = (string) get_option( 'blog_public', '1' );
		$blog_public_changed = ( (string) ( $baseline['blog_public'] ?? '1' ) !== $current_blog_public );

		$missing_posts        = [];
		$indexability_regress = [];
		$canonical_drifts     = [];
		$slug_changes         = [];
		$findings             = [];
		$verified_count       = 0;

		// Verify EVERY baselined post directly by ID (immune to new posts shifting WP_Query windows).
		foreach ( $baseline['posts'] as $pid => $base_row ) {
			$pid_int = (int) $pid;
			if ( $pid_int <= 0 || ! is_array( $base_row ) ) {
				continue;
			}
			$verified_count++;
			$live_post = get_post( $pid_int );
			if ( ! $live_post instanceof WP_Post || 'publish' !== (string) $live_post->post_status ) {
				$missing_posts[] = [
					'post_id'     => $pid_int,
					'url_path'    => (string) ( $base_row['url_path'] ?? '' ),
					'live_status' => $live_post instanceof WP_Post ? (string) $live_post->post_status : 'deleted',
				];
				continue;
			}

			$cur_row = $this->extract_post_invariant( $live_post );

			if ( empty( $base_row['noindex'] ) && ! empty( $cur_row['noindex'] ) ) {
				$indexability_regress[] = [
					'post_id'  => $pid_int,
					'url_path' => (string) $cur_row['url_path'],
				];
			}
			if ( (string) ( $base_row['canonical'] ?? '' ) !== (string) ( $cur_row['canonical'] ?? '' ) ) {
				$canonical_drifts[] = [
					'post_id'          => $pid_int,
					'before_canonical' => (string) ( $base_row['canonical'] ?? '' ),
					'after_canonical'  => (string) ( $cur_row['canonical'] ?? '' ),
				];
			}
			if ( (string) ( $base_row['slug'] ?? '' ) !== (string) ( $cur_row['slug'] ?? '' ) ) {
				$slug_changes[] = [
					'post_id'     => $pid_int,
					'before_slug' => (string) ( $base_row['slug'] ?? '' ),
					'after_slug'  => (string) ( $cur_row['slug'] ?? '' ),
				];
			}
		}

		$current_snapshot    = $this->capture_invariants( max( $limit, count( $baseline['posts'] ) ) );
		$new_duplicate_slugs = array_values(
			array_diff( (array) $current_snapshot['duplicate_slugs'], (array) ( $baseline['duplicate_slugs'] ?? [] ) )
		);

		if ( $blog_public_changed && '0' === $current_blog_public ) {
			$findings[] = Finding_Formatter::make(
				'reg-blog-public',
				'regression_blog_public_disabled',
				'critical',
				1.0,
				[ '/' ],
				[ 'before' => $baseline['blog_public'], 'after' => $current_blog_public ],
				[ 'tool' => 'audit_site_health', 'summary' => 'Site-wide blog_public flipped to 0 (Discourage search engines).' ],
				true
			);
		}
		if ( ! empty( $indexability_regress ) ) {
			$findings[] = Finding_Formatter::make(
				'reg-noindex',
				'regression_noindex_introduced',
				'high',
				0.98,
				array_map( static fn( array $r ): string => (string) $r['url_path'], $indexability_regress ),
				[ 'count' => count( $indexability_regress ), 'items' => $indexability_regress ],
				[ 'tool' => 'audit_indexability_conflicts', 'summary' => sprintf( '%d previously indexable post(s) became noindex.', count( $indexability_regress ) ) ],
				true
			);
		}
		if ( ! empty( $missing_posts ) ) {
			$findings[] = Finding_Formatter::make(
				'reg-missing-posts',
				'regression_posts_unpublished',
				'high',
				0.95,
				array_map( static fn( array $r ): string => (string) $r['url_path'], $missing_posts ),
				[ 'count' => count( $missing_posts ), 'items' => $missing_posts ],
				[ 'tool' => 'manage_404_and_redirects', 'summary' => sprintf( '%d published post(s) disappeared or were unpublished.', count( $missing_posts ) ) ],
				true
			);
		}
		if ( ! empty( $slug_changes ) ) {
			$findings[] = Finding_Formatter::make(
				'reg-slug-changes',
				'regression_slug_changed',
				'medium',
				0.95,
				[],
				[ 'count' => count( $slug_changes ), 'items' => $slug_changes ],
				[ 'tool' => 'manage_404_and_redirects', 'summary' => sprintf( '%d post slug(s) changed; verify 301 redirects exist.', count( $slug_changes ) ) ],
				true
			);
		}

		$regressions_count = ( $blog_public_changed && '0' === $current_blog_public ? 1 : 0 )
			+ count( $missing_posts )
			+ count( $indexability_regress )
			+ count( $canonical_drifts )
			+ count( $slug_changes )
			+ count( $new_duplicate_slugs );

		$passed = (
			0 === count( $missing_posts )
			&& 0 === count( $indexability_regress )
			&& ! ( $blog_public_changed && '0' === $current_blog_public )
		);

		return [
			'action'                   => 'regression_guard',
			'guard_mode'               => 'verify',
			'snapshot_id'              => $snapshot_id,
			'verified_post_count'      => $verified_count,
			'passed'                   => $passed,
			'regressions_count'        => $regressions_count,
			'blog_public_changed'      => $blog_public_changed,
			'missing_posts'            => $missing_posts,
			'indexability_regressions' => $indexability_regress,
			'canonical_drifts'         => $canonical_drifts,
			'slug_changes'             => $slug_changes,
			'new_duplicate_slugs'      => $new_duplicate_slugs,
			'findings'                 => $findings,
		];
	}

	/**
	 * Capture deterministic SEO invariants ordered stably by post ID ASC.
	 *
	 * @return array<string, mixed>
	 */
	private function capture_invariants( int $limit ): array {
		$allowed = $this->guard->get_allowed_post_types();
		$posts   = [];

		if ( ! empty( $GLOBALS['wp_test_posts'] ) && is_array( $GLOBALS['wp_test_posts'] ) ) {
			$filtered = [];
			foreach ( $GLOBALS['wp_test_posts'] as $p ) {
				if ( $p instanceof WP_Post && 'publish' === $p->post_status && in_array( $p->post_type, $allowed, true ) ) {
					$filtered[] = $p;
				}
			}
			usort( $filtered, static fn( WP_Post $a, WP_Post $b ): int => ( (int) $a->ID ) <=> ( (int) $b->ID ) );
			$posts = array_slice( $filtered, 0, $limit );
		} else {
			$q     = new WP_Query(
				[
					'post_type'      => $allowed,
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'has_password'   => false,
					'no_found_rows'  => true,
				]
			);
			$posts = is_array( $q->posts ) ? $q->posts : [];
		}

		$post_map   = [];
		$slug_count = [];
		foreach ( $posts as $p ) {
			if ( ! $p instanceof WP_Post ) {
				continue;
			}
			$pid              = (int) $p->ID;
			$inv              = $this->extract_post_invariant( $p );
			$post_map[ $pid ] = $inv;
			$slug             = (string) $inv['slug'];
			if ( '' !== $slug ) {
				$slug_count[ $slug ] = ( $slug_count[ $slug ] ?? 0 ) + 1;
			}
		}

		$dup_slugs = array_keys( array_filter( $slug_count, static fn( int $c ): bool => $c > 1 ) );

		return [
			'captured_at'     => gmdate( 'c' ),
			'blog_public'     => (string) get_option( 'blog_public', '1' ),
			'posts'           => $post_map,
			'duplicate_slugs' => $dup_slugs,
		];
	}

	/**
	 * @return array{slug: string, url_path: string, noindex: bool, canonical: string, post_type: string}
	 */
	private function extract_post_invariant( WP_Post $p ): array {
		$pid    = (int) $p->ID;
		$slug   = (string) $p->post_name;
		$robots = $this->adapter->get_robots( $pid );
		$canon  = trim( (string) $this->adapter->get_field( $pid, 'canonical' ) );
		$path   = Path_Normalizer::normalize_path( (string) get_permalink( $pid ) );
		if ( '' === $path || '/' === $path ) {
			$path = '/' . ltrim( $slug, '/' );
		}

		return [
			'slug'      => $slug,
			'url_path'  => $path,
			'noindex'   => in_array( 'noindex', $robots, true ) || ! empty( $robots['noindex'] ),
			'canonical' => $canon,
			'post_type' => (string) $p->post_type,
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function persist_baseline( string $snapshot_id, array $payload ): string {
		if ( $this->snapshots->table_exists() ) {
			$saved = $this->snapshots->save(
				Snapshot_Store::TYPE_REGRESSION_BASELINE,
				$snapshot_id,
				$payload,
				0,
				(string) ( $payload['captured_at'] ?? gmdate( 'c' ) ),
				true
			);
			if ( $saved > 0 ) {
				delete_option( 'wp_seo_mcp_regression_baseline_' . $snapshot_id );
				return 'snapshots_table';
			}
		}

		update_option( 'wp_seo_mcp_regression_baseline_' . $snapshot_id, $payload, false );
		return 'wp_options_fallback';
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function load_baseline( string $snapshot_id ): ?array {
		if ( $this->snapshots->table_exists() ) {
			$row = $this->snapshots->get_latest( Snapshot_Store::TYPE_REGRESSION_BASELINE, $snapshot_id );
			if ( is_array( $row ) && is_array( $row['payload'] ?? null ) && isset( $row['payload']['posts'] ) ) {
				return $row['payload'];
			}
		}

		$legacy_key = 'wp_seo_mcp_regression_baseline_' . $snapshot_id;
		$legacy     = get_option( $legacy_key, null );
		if ( is_array( $legacy ) && isset( $legacy['posts'] ) ) {
			if ( $this->snapshots->table_exists() ) {
				$this->snapshots->save(
					Snapshot_Store::TYPE_REGRESSION_BASELINE,
					$snapshot_id,
					$legacy,
					0,
					isset( $legacy['captured_at'] ) ? (string) $legacy['captured_at'] : null,
					true
				);
				delete_option( $legacy_key );
			}
			return $legacy;
		}

		return null;
	}
}
