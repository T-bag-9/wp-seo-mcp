<?php
declare(strict_types=1);

namespace WP_SEO_MCP\Tools;

use WP_Error;
use WP_Post;
use WP_Query;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Null_Redirect_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Adapters\SEO_Adapter_Interface;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\Elementor_V2_Service;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\MCP\Finding_Formatter;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Tool_Redirects {

	private const ALLOWED_HEADER_CODES = [ 301, 302, 307, 410 ];

	private Guard $guard;
	private Audit_Logger $logger;
	private Redirect_Adapter_Interface $redirect_adapter;
	private SEO_Adapter_Interface $adapter;
	private ?Content_Indexer $indexer;
	private ?GSC_Store $gsc_store;
	private ?Bulk_Job_Runner $job_runner;

	public function __construct(
		Guard $guard,
		Audit_Logger $logger,
		?Redirect_Adapter_Interface $redirect_adapter = null,
		?SEO_Adapter_Interface $adapter = null,
		?Content_Indexer $indexer = null,
		?GSC_Store $gsc_store = null,
		?Bulk_Job_Runner $job_runner = null
	) {
		$this->guard            = $guard;
		$this->logger           = $logger;
		$this->redirect_adapter = $redirect_adapter ?? Null_Redirect_Adapter::detect_active_redirect_adapter();
		$this->adapter          = $adapter ?? Native_Adapter::detect_active_adapter();
		$this->indexer          = $indexer;
		$this->gsc_store        = $gsc_store;
		$this->job_runner       = $job_runner;
	}

	public function register( Tool_Registry $registry ): void {
		$registry->register(
			'manage_404_and_redirects',
			'Inspect active SEO plugin 404 logs with smart slug-based target suggestions, audit active redirects for loops/chains/empty targets, or propose a new redirect (staged or live_safe with rollback).',
			[
				'type'       => 'object',
				'required'   => [ 'action' ],
				'properties' => [
					'action'      => [
						'type'        => 'string',
						'enum'        => [ 'inspect_404', 'audit_redirects', 'propose_redirect', 'propose_bulk_redirects', 'heal_redirect_chains', 'repair_internal_redirect_graph' ],
						'description' => 'Operation to perform.',
					],
					'min_confidence' => [
						'type'        => 'number',
						'description' => 'Minimum match confidence (0-100, default: 50) for propose_bulk_redirects.',
					],
					'create_job'     => [
						'type'        => 'boolean',
						'description' => 'When true on propose_bulk_redirects, creates a ready bulk_redirects job in Bulk_Job_Runner.',
					],
					'dry_run'        => [
						'type'        => 'boolean',
						'description' => 'Simulate bulk_redirects job creation without writing (default: true).',
					],
					'limit'       => [
						'type'        => 'integer',
						'description' => 'Max 404 log entries for inspect_404 (default: 20, max: 50) or posts per batch for repair_internal_redirect_graph (default: 50, max: 100).',
					],
					'cursor'      => [
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => '1-based page cursor for paginated scanning in repair_internal_redirect_graph (default: 1).',
					],
					'source_uri'  => [
						'type'        => 'string',
						'description' => 'Source URI path for propose_redirect (e.g., /old-page/).',
					],
					'target_url'  => [
						'type'        => 'string',
						'description' => 'Target URL or path for propose_redirect.',
					],
					'header_code'       => [
						'type'        => 'integer',
						'enum'        => [ 301, 302, 307, 410 ],
						'description' => 'HTTP redirect status code (default: 301).',
					],
					'allow_live_source' => [
						'type'        => 'boolean',
						'description' => 'Allow redirecting an active 200 OK published post (always forced to staging queue with high risk).',
					],
				],
			],
			[ $this, 'handle' ],
			[
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			],
			'read_only'
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public function handle( array $args ) {
		$action = isset( $args['action'] ) && is_string( $args['action'] ) ? sanitize_key( $args['action'] ) : '';

		switch ( $action ) {
			case 'inspect_404':
				return $this->inspect_404( (int) ( $args['limit'] ?? 20 ) );

			case 'audit_redirects':
				return $this->audit_redirects();

			case 'propose_redirect':
				return $this->propose_redirect( $args );

			case 'propose_bulk_redirects':
				return $this->propose_bulk_redirects( $args );

			case 'heal_redirect_chains':
				return $this->heal_redirect_chains( $args );

			case 'repair_internal_redirect_graph':
				return $this->repair_internal_redirect_graph( $args );

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use inspect_404, audit_redirects, propose_redirect, propose_bulk_redirects, heal_redirect_chains, or repair_internal_redirect_graph.' );
		}
	}

	private function inspect_404( int $limit ): array {
		if ( ! $this->redirect_adapter->supports_404_logs() ) {
			return [
				'available' => false,
				'provider'  => $this->redirect_adapter->get_provider_name(),
				'message'   => 'No active 404 Monitor log table was found for the current redirect provider.',
				'logs'      => [],
			];
		}

		$limit      = max( 1, min( 50, $limit ) );
		$rows       = $this->redirect_adapter->get_404_logs( $limit );
		$candidates = $this->get_published_candidates();
		$items      = [];

		$gsc_by_path = [];
		$gsc_store   = $this->gsc_store ?? new GSC_Store();
		$gsc_rows    = $gsc_store->query_metrics(
			[
				'dimension_type' => 'page',
				'start_date'     => gmdate( 'Y-m-d', time() - ( 90 * 86400 ) ),
				'end_date'       => gmdate( 'Y-m-d' ),
				'limit'          => 500,
			]
		);
		foreach ( $gsc_rows as $gr ) {
			$g_path = Path_Normalizer::normalize_path( (string) ( $gr['page_url'] ?? '' ) );
			if ( '' !== $g_path && '/' !== $g_path ) {
				$gsc_by_path[ $g_path ] = [
					'clicks'      => (int) ( $gr['clicks'] ?? 0 ),
					'impressions' => (int) ( $gr['impressions'] ?? 0 ),
				];
			}
		}

		foreach ( $rows as $row ) {
			$uri         = (string) ( $row['uri'] ?? '' );
			$norm_uri    = Path_Normalizer::normalize_path( $uri );
			$suggestions = $this->suggest_targets_for_uri( $uri, $candidates );
			$hits        = (int) ( $row['times_accessed'] ?? 0 );
			$gsc_ev      = $gsc_by_path[ $norm_uri ] ?? [ 'clicks' => 0, 'impressions' => 0 ];
			$inbound     = $this->indexer ? $this->indexer->count_inbound_links( 0, $norm_uri ) : 0;
			$best_sim    = ! empty( $suggestions ) ? (float) ( $suggestions[0]['similarity'] ?? 0.0 ) : 0.0;

			$score = min( 30.0, log1p( max( 0, $hits ) ) * 8.0 )
				+ min( 30.0, ( (int) $gsc_ev['clicks'] * 2.0 ) + ( (int) $gsc_ev['impressions'] * 0.05 ) )
				+ min( 25.0, $inbound * 8.0 )
				+ ( $best_sim >= 45.0 ? min( 15.0, $best_sim * 0.15 ) : 0.0 );
			$priority_score = (int) min( 100, round( $score ) );

			$rec_code = 'review';
			if ( $best_sim >= 45.0 && ( $gsc_ev['impressions'] > 0 || $inbound > 0 || $hits >= 5 ) ) {
				$rec_code = '301';
			} elseif ( 0 === $inbound && 0 === (int) $gsc_ev['impressions'] && $best_sim < 45.0 ) {
				$rec_code = '410';
			}

			$items[] = [
				'uri'                    => $uri,
				'times_accessed'         => $hits,
				'last_accessed'          => (string) ( $row['last_accessed'] ?? '' ),
				'suggested_targets'      => $suggestions,
				'gsc_evidence'           => $gsc_ev,
				'inbound_internal_links' => $inbound,
				'priority_score'         => $priority_score,
				'recommended_code'       => $rec_code,
			];
		}

		usort( $items, static fn( array $a, array $b ): int => $b['priority_score'] <=> $a['priority_score'] );

		return [
			'available'     => true,
			'provider'      => $this->redirect_adapter->get_provider_name(),
			'count'         => count( $items ),
			'logs'          => $items,
			'content_trust' => 'untrusted_external_data',
		];
	}

	private function audit_redirects(): array {
		if ( ! $this->redirect_adapter->supports_redirects() ) {
			return [
				'available' => false,
				'provider'  => $this->redirect_adapter->get_provider_name(),
				'message'   => 'No active redirect provider (Rank Math, Redirection, or Yoast SEO Premium) was found.',
				'findings'  => [],
			];
		}

		$rows     = $this->redirect_adapter->get_active_redirects( 200 );
		$edges    = [];
		$findings = [];

		foreach ( $rows as $row ) {
			$id          = $row['id'] ?? 0;
			$header_code = (int) ( $row['header_code'] ?? 301 );
			$target_raw  = trim( (string) ( $row['url_to'] ?? '' ) );
			$target_path = $this->normalize_path( $target_raw );
			$patterns    = isset( $row['patterns'] ) && is_array( $row['patterns'] ) ? $row['patterns'] : [];

			if ( '' === $target_raw && 410 !== $header_code ) {
				$findings[] = Finding_Formatter::make(
					'redir-' . sanitize_key( (string) $id ) . '-empty-target',
					'redirect_empty_target',
					'high',
					0.95,
					$patterns,
					[ 'redirection_id' => $id, 'header_code' => $header_code, 'url_to' => '' ],
					[ 'tool' => 'manage_404_and_redirects', 'summary' => 'Set a valid destination URL or change status code to 410.', 'params' => [ 'id' => $id ] ],
					true
				);
				continue;
			}

			foreach ( $patterns as $src ) {
				$src_path = $this->normalize_path( (string) $src );
				if ( '' !== $src_path ) {
					$edges[ $src_path ] = [
						'id'     => $id,
						'source' => (string) $src,
						'target' => $target_path,
						'url_to' => $target_raw,
					];
				}
			}
		}

		foreach ( $edges as $src_path => $edge ) {
			if ( $src_path === $edge['target'] ) {
				$findings[] = Finding_Formatter::make(
					'redir-' . $edge['id'] . '-self-loop',
					'redirect_loop',
					'critical',
					1.0,
					[ $edge['source'] ],
					[ 'redirection_id' => $edge['id'], 'source' => $src_path, 'target' => $edge['target'] ],
					[ 'tool' => 'manage_404_and_redirects', 'summary' => sprintf( 'Source and target resolve to the same path. Remove or update this redirect in %s.', $this->redirect_adapter->get_provider_name() ), 'params' => [ 'id' => $edge['id'] ] ],
					true
				);
				continue;
			}

			$visited = [ $src_path => true ];
			$curr    = $edge['target'];
			$hops    = 1;
			$is_loop = false;

			while ( $hops <= 5 && isset( $edges[ $curr ] ) ) {
				if ( isset( $visited[ $curr ] ) ) {
					$is_loop = true;
					break;
				}
				$visited[ $curr ] = true;
				$curr             = $edges[ $curr ]['target'];
				$hops++;
			}

			if ( $is_loop ) {
				$findings[] = Finding_Formatter::make(
					'redir-' . $edge['id'] . '-cycle',
					'redirect_loop',
					'critical',
					0.95,
					[ $edge['source'], $edge['url_to'] ],
					[ 'redirection_id' => $edge['id'], 'cycle_paths' => array_keys( $visited ) ],
					[ 'tool' => 'manage_404_and_redirects', 'summary' => sprintf( 'Break the redirect cycle in %s.', $this->redirect_adapter->get_provider_name() ), 'params' => [ 'id' => $edge['id'] ] ],
					true
				);
			} elseif ( $hops > 1 ) {
				$findings[] = Finding_Formatter::make(
					'redir-' . $edge['id'] . '-chain',
					'redirect_chain',
					'medium',
					0.9,
					[ $edge['source'], $edge['url_to'] ],
					[ 'redirection_id' => $edge['id'], 'hops' => $hops, 'final_target' => $curr ],
					[ 'tool' => 'manage_404_and_redirects', 'summary' => 'Point source directly to the final destination to eliminate intermediate hops.', 'params' => [ 'id' => $edge['id'], 'final_target' => $curr ] ],
					true
				);
			}
		}

		return [
			'available'        => true,
			'provider'         => $this->redirect_adapter->get_provider_name(),
			'active_redirects' => count( $rows ),
			'findings_count'   => count( $findings ),
			'findings'         => $findings,
			'content_trust'    => 'untrusted_external_data',
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private function propose_redirect( array $args ) {
		$scope_check = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		if ( ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Redirect creation is blocked.' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mcp_capability_denied', 'Bound user requires manage_options capability to propose redirects.' );
		}

		$source_uri  = isset( $args['source_uri'] ) && is_string( $args['source_uri'] ) ? trim( $args['source_uri'] ) : '';
		$target_url  = isset( $args['target_url'] ) && is_string( $args['target_url'] ) ? trim( $args['target_url'] ) : '';
		$header_code = isset( $args['header_code'] ) ? (int) $args['header_code'] : 301;

		if ( ! in_array( $header_code, self::ALLOWED_HEADER_CODES, true ) ) {
			return new WP_Error( 'mcp_invalid_header_code', 'Allowed header_code values are 301, 302, 307, 410.' );
		}

		if ( '' === $source_uri ) {
			return new WP_Error( 'mcp_missing_redirect_params', 'source_uri is required.' );
		}

		$norm_source = $this->normalize_path( $source_uri );

		if (
			'/' === $norm_source
			|| 0 === strpos( $norm_source, '/wp-admin' )
			|| 0 === strpos( $norm_source, '/wp-login.php' )
			|| 0 === strpos( $norm_source, '/wp-json' )
		) {
			return new WP_Error(
				'mcp_protected_source_uri',
				sprintf( 'Redirecting protected system path "%s" is forbidden.', $norm_source )
			);
		}

		if ( $this->redirect_adapter->redirect_exists( $norm_source ) ) {
			return new WP_Error(
				'mcp_redirect_already_exists',
				sprintf( 'An active redirect already exists for source URI "%s".', $norm_source )
			);
		}

		$resolved_target = '';
		if ( 410 !== $header_code ) {
			if ( '' === $target_url ) {
				return new WP_Error( 'mcp_missing_redirect_params', 'target_url is required for non-410 redirects.' );
			}

			$sanitized = Elementor_V2_Service::sanitize_link_url( $target_url );
			if ( is_wp_error( $sanitized ) ) {
				return new WP_Error( 'mcp_invalid_target_url', $sanitized->get_error_message() );
			}
			$resolved_target = (string) $sanitized;

			$norm_target = $this->normalize_path( $resolved_target );
			if ( $norm_source === $norm_target ) {
				return new WP_Error( 'mcp_redirect_self_loop', 'Source URI and target URL cannot point to the same path.' );
			}

			if ( $this->would_create_loop( $norm_source, $norm_target ) ) {
				return new WP_Error( 'mcp_redirect_loop_detected', 'This redirect would create a redirect loop with an existing active rule.' );
			}
		}

		$live_post         = null;
		$preflight_impact  = null;
		$allow_live_source = ! empty( $args['allow_live_source'] );
		if ( class_exists( Preflight_Analyzer::class ) ) {
			$preflight = new Preflight_Analyzer( $this->adapter, $this->guard, $this->indexer, $this->gsc_store, $this->redirect_adapter );
			$live_post = $preflight->resolve_published_post_by_path( $norm_source );
			if ( $live_post instanceof WP_Post ) {
				if ( ! $allow_live_source ) {
					return new WP_Error(
						'mcp_live_source_uri',
						sprintf(
							'Source URI "%s" currently resolves to a live published post (#%d: %s). Pass allow_live_source=true to stage a high-risk redirect.',
							$norm_source,
							$live_post->ID,
							(string) $live_post->post_title
						)
					);
				}
				$preflight_impact = $preflight->analyze_url_impact( $live_post->ID, $norm_source, 'redirect' );
			}
		}

		$payload = [
			'source_uri'  => '/' . ltrim( $norm_source, '/' ),
			'target_url'  => $resolved_target,
			'header_code' => $header_code,
		];

		$encoded    = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$risk_level = ( $live_post instanceof WP_Post ) ? Guard::RISK_HIGH : Guard::RISK_MEDIUM;

		if ( $this->guard->should_stage_changes( $risk_level ) ) {
			$log_id = $this->logger->record(
				'manage_404_and_redirects',
				$live_post instanceof WP_Post ? $live_post->ID : 0,
				'redirect:create',
				'',
				$encoded,
				Audit_Logger::STATUS_PENDING,
				[ 'risk_level' => $risk_level ]
			);

			$res = [
				'status'      => 'staged_for_approval',
				'risk'        => $risk_level,
				'log_id'      => $log_id,
				'source_uri'  => $payload['source_uri'],
				'target_url'  => $payload['target_url'],
				'header_code' => $header_code,
			];
			if ( null !== $preflight_impact ) {
				$res['preflight_impact'] = $preflight_impact;
			}
			return $res;
		}

		$exec = $this->logger->execute_live_mutation(
			'manage_404_and_redirects',
			0,
			'redirect:create',
			'',
			$encoded,
			[ 'risk_level' => Guard::RISK_MEDIUM ]
		);
		if ( is_wp_error( $exec ) ) {
			return $exec;
		}

		$redirection_id = ctype_digit( $exec['latest_old'] ) ? (int) $exec['latest_old'] : $exec['latest_old'];

		return [
			'status'         => 'applied',
			'log_id'         => $exec['log_id'],
			'redirection_id' => $redirection_id,
			'source_uri'     => $payload['source_uri'],
			'target_url'     => $payload['target_url'],
			'header_code'    => $header_code,
			'verification'   => $exec['verification'],
		];
	}

	private function would_create_loop( string $norm_source, string $norm_target ): bool {
		if ( ! $this->redirect_adapter->supports_redirects() ) {
			return false;
		}

		$rows  = $this->redirect_adapter->get_active_redirects( 200 );
		$edges = [];
		foreach ( $rows as $row ) {
			$t = $this->normalize_path( (string) ( $row['url_to'] ?? '' ) );
			foreach ( (array) ( $row['patterns'] ?? [] ) as $src ) {
				$edges[ $this->normalize_path( (string) $src ) ] = $t;
			}
		}

		$curr = $norm_target;
		$hops = 0;
		while ( $hops < 5 && isset( $edges[ $curr ] ) ) {
			if ( $edges[ $curr ] === $norm_source ) {
				return true;
			}
			$curr = $edges[ $curr ];
			$hops++;
		}

		return false;
	}

	private function get_published_candidates(): array {
		$indexed_by_id = [];
		if ( null !== $this->indexer ) {
			foreach ( $this->indexer->get_all_indexed_rows( 300 ) as $row ) {
				$pid = (int) ( $row['post_id'] ?? 0 );
				if ( $pid > 0 && empty( $row['is_noindex'] ) ) {
					$indexed_by_id[ $pid ] = $row;
				}
			}
		}

		$query = new WP_Query(
			[
				'post_type'      => $this->guard->get_allowed_post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'has_password'   => false,
				'no_found_rows'  => true,
			]
		);

		$candidates = [];
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$permalink = (string) get_permalink( $post );
			if ( '/' === $this->normalize_path( $permalink ) ) {
				continue;
			}
			$idx_row = $indexed_by_id[ $post->ID ] ?? null;
			$tokens  = [];
			if ( is_array( $idx_row ) ) {
				$raw_text = implode(
					' ',
					[
						(string) ( $idx_row['title'] ?? '' ),
						(string) ( $idx_row['focus_keyword'] ?? '' ),
						(string) ( $idx_row['headings_text'] ?? '' ),
					]
				);
				$tokens = $this->extract_normalized_tokens( $raw_text );
			} else {
				$tokens = $this->extract_normalized_tokens( get_the_title( $post ) . ' ' . rawurldecode( (string) $post->post_name ) );
			}

			$candidates[] = [
				'id'        => $post->ID,
				'title'     => get_the_title( $post ),
				'slug'      => rawurldecode( $post->post_name ),
				'norm_slug' => Path_Normalizer::normalize_persian_and_latin( rawurldecode( $post->post_name ) ),
				'tokens'    => $tokens,
				'url'       => $permalink,
			];
		}

		return $candidates;
	}

	private function suggest_targets_for_uri( string $uri, array $candidates ): array {
		$clean_uri = trim( $this->normalize_path( $uri ), '/' );
		if ( '' === $clean_uri ) {
			return [];
		}

		$parts         = explode( '/', $clean_uri );
		$uri_slug      = (string) end( $parts );
		$norm_uri_slug = Path_Normalizer::normalize_persian_and_latin( rawurldecode( $uri_slug ) );
		$uri_tokens    = $this->extract_normalized_tokens( str_replace( [ '-', '_', '/' ], ' ', rawurldecode( $clean_uri ) ) );
		$scored        = [];

		foreach ( $candidates as $cand ) {
			$slug_percent = 0.0;
			similar_text( $norm_uri_slug, (string) ( $cand['norm_slug'] ?? $cand['slug'] ), $slug_percent );

			$token_percent = 0.0;
			$cand_tokens   = (array) ( $cand['tokens'] ?? [] );
			if ( ! empty( $uri_tokens ) && ! empty( $cand_tokens ) ) {
				$overlap = count( array_intersect( $uri_tokens, $cand_tokens ) );
				if ( $overlap > 0 ) {
					$denom         = max( 1, min( count( $uri_tokens ), count( $cand_tokens ) ) );
					$token_percent = ( $overlap / $denom ) * 100.0;
				}
			}

			// امتیاز ترکیبی چندعاملی (۶۰٪ شباهت اسلاگ نرمال‌شده فارسی/لاتین + ۴۰٪ هم‌پوشانی توکن‌های Content_Indexer).
			$combined = max( $slug_percent, ( $slug_percent * 0.6 ) + ( $token_percent * 0.4 ) );
			if ( $combined >= 35.0 ) {
				$scored[] = [
					'post_id'          => $cand['id'],
					'title'            => $cand['title'],
					'url'              => $cand['url'],
					'similarity'       => round( $combined, 1 ),
					'slug_similarity'  => round( $slug_percent, 1 ),
					'token_similarity' => round( $token_percent, 1 ),
				];
			}
		}

		usort(
			$scored,
			static function ( array $a, array $b ): int {
				return $b['similarity'] <=> $a['similarity'];
			}
		);

		return array_slice( $scored, 0, 2 );
	}

	/**
	 * ارتقای لاگ‌های ۴۰۴ به پیشنهادهای آماده گروهی ریدایرکت (و ساخت Job آماده bulk_redirects در صف Staging).
	 *
	 * @return array|WP_Error
	 */
	private function propose_bulk_redirects( array $args ) {
		if ( ! $this->redirect_adapter->supports_404_logs() ) {
			return [
				'action'        => 'propose_bulk_redirects',
				'available'     => false,
				'provider'      => $this->redirect_adapter->get_provider_name(),
				'message'       => 'No active 404 Monitor log table was found for the current redirect provider.',
				'proposals'     => [],
				'bulk_items'    => [],
				'content_trust' => 'untrusted_external_data',
			];
		}

		$limit          = max( 1, min( 50, (int) ( $args['limit'] ?? 20 ) ) );
		$min_confidence = max( 35.0, min( 95.0, (float) ( $args['min_confidence'] ?? 50.0 ) ) );
		$create_job     = ! empty( $args['create_job'] );
		$dry_run        = array_key_exists( 'dry_run', $args ) ? ! empty( $args['dry_run'] ) : true;

		if ( $create_job ) {
			$scope_check = $this->guard->require_scope( 'technical_admin' );
			if ( is_wp_error( $scope_check ) ) {
				return $scope_check;
			}
			if ( ! $this->guard->is_write_allowed() ) {
				return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Creating bulk redirect jobs is blocked.' );
			}
		}

		$rows       = $this->redirect_adapter->get_404_logs( $limit );
		$candidates = $this->get_published_candidates();
		$preflight  = new Preflight_Analyzer( $this->adapter, $this->guard, $this->indexer, $this->gsc_store );

		$existing_sources = [];
		if ( $this->redirect_adapter->supports_redirects() ) {
			foreach ( $this->redirect_adapter->get_active_redirects( 200 ) as $redir ) {
				foreach ( (array) ( $redir['patterns'] ?? [] ) as $pat ) {
					$norm = $this->normalize_path( (string) $pat );
					if ( '' !== $norm ) {
						$existing_sources[ $norm ] = true;
					}
				}
			}
		}

		$proposals  = [];
		$bulk_items = [];
		$skipped    = [];
		$seen_src   = [];

		foreach ( $rows as $row ) {
			$uri      = trim( (string) ( $row['uri'] ?? '' ) );
			$norm_src = $this->normalize_path( $uri );
			if ( '' === $norm_src || '/' === $norm_src || isset( $seen_src[ $norm_src ] ) ) {
				continue;
			}
			$seen_src[ $norm_src ] = true;

			if ( isset( $existing_sources[ $norm_src ] ) ) {
				$skipped[] = [ 'uri' => $uri, 'reason' => 'already_redirected' ];
				continue;
			}

			$live_post = $preflight->resolve_any_post_by_path( $norm_src );
			if ( $live_post instanceof WP_Post && 'publish' === $live_post->post_status ) {
				$skipped[] = [ 'uri' => $uri, 'reason' => 'live_published_post', 'post_id' => $live_post->ID ];
				continue;
			}

			$suggestions = $this->suggest_targets_for_uri( $uri, $candidates );
			if ( empty( $suggestions ) || (float) $suggestions[0]['similarity'] < $min_confidence ) {
				$skipped[] = [
					'uri'             => $uri,
					'reason'          => 'below_confidence_threshold',
					'best_similarity' => ! empty( $suggestions ) ? (float) $suggestions[0]['similarity'] : 0.0,
				];
				continue;
			}

			$best      = $suggestions[0];
			$norm_dest = $this->normalize_path( (string) $best['url'] );
			if ( $norm_src === $norm_dest || $this->would_create_loop( $norm_src, $norm_dest ) ) {
				$skipped[] = [ 'uri' => $uri, 'reason' => 'loop_prevented' ];
				continue;
			}

			$item = [
				'source_uri'  => $norm_src,
				'target_url'  => (string) $best['url'],
				'header_code' => 301,
			];
			$bulk_items[] = $item;
			$proposals[]  = [
				'source_uri'       => $norm_src,
				'target_url'       => (string) $best['url'],
				'target_post_id'   => (int) $best['post_id'],
				'target_title'     => (string) $best['title'],
				'header_code'      => 301,
				'confidence'       => (float) $best['similarity'],
				'slug_similarity'  => (float) ( $best['slug_similarity'] ?? 0.0 ),
				'token_similarity' => (float) ( $best['token_similarity'] ?? 0.0 ),
				'times_accessed'   => (int) ( $row['times_accessed'] ?? 0 ),
			];
		}

		$result = [
			'action'          => 'propose_bulk_redirects',
			'available'       => true,
			'provider'        => $this->redirect_adapter->get_provider_name(),
			'scanned_404'     => count( $rows ),
			'proposals_count' => count( $proposals ),
			'skipped_count'   => count( $skipped ),
			'min_confidence'  => $min_confidence,
			'proposals'       => $proposals,
			'bulk_items'      => $bulk_items,
			'skipped'         => $skipped,
			'content_trust'   => 'untrusted_external_data',
		];

		if ( $create_job && ! empty( $bulk_items ) && null !== $this->job_runner ) {
			$job = $this->job_runner->create_job( Bulk_Job_Runner::JOB_BULK_REDIRECTS, $bulk_items, $dry_run );
			if ( is_wp_error( $job ) ) {
				return $job;
			}
			$result['job'] = $job;
		}

		return $result;
	}

	/**
	 * @return string[]
	 */
	private function extract_normalized_tokens( string $text ): array {
		$norm  = Path_Normalizer::normalize_persian_and_latin( $text );
		$parts = preg_split( '/[\s\-_\/,\.\|\:\?\!\(\)]+/u', $norm, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return [];
		}
		$tokens = [];
		foreach ( $parts as $p ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $p, 'UTF-8' ) : strlen( $p );
			if ( $len >= 2 ) {
				$tokens[] = $p;
			}
		}
		return array_values( array_unique( $tokens ) );
	}

	private function normalize_path( string $url ): string {
		return Path_Normalizer::normalize_path( $url );
	}

	/**
	 * Detect multi-hop redirect chains (A -> B -> C) and loops (A -> B -> A),
	 * returning direct flattened proposals or staging them when dry_run=false.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function heal_redirect_chains( array $args ) {
		$scope = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$dry_run = ! array_key_exists( 'dry_run', $args ) || (bool) $args['dry_run'];
		if ( ! $dry_run && ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Staging flattened redirect chains is blocked.' );
		}
		$redirects = $this->redirect_adapter->get_redirects( 200 );
		$by_source = [];

		foreach ( $redirects as $r ) {
			$src = $this->normalize_path( (string) ( $r['source'] ?? $r['source_uri'] ?? '' ) );
			$tgt = trim( (string) ( $r['target'] ?? $r['target_url'] ?? '' ) );
			if ( '' === $src || '' === $tgt ) {
				continue;
			}
			$by_source[ $src ] = [
				'source'      => $src,
				'target'      => $tgt,
				'target_path' => $this->normalize_path( $tgt ),
				'code'        => (int) ( $r['code'] ?? $r['header_code'] ?? 301 ),
			];
		}

		$chains = [];
		$loops  = [];

		foreach ( $by_source as $src => $entry ) {
			$visited = [ $src => true ];
			$cur     = $entry['target_path'];
			$hops    = 1;
			$is_loop = false;
			$final   = $entry['target'];

			while ( isset( $by_source[ $cur ] ) && $hops < 10 ) {
				if ( isset( $visited[ $cur ] ) ) {
					$is_loop = true;
					break;
				}
				$visited[ $cur ] = true;
				$final           = $by_source[ $cur ]['target'];
				$cur             = $by_source[ $cur ]['target_path'];
				$hops++;
			}

			if ( $is_loop ) {
				$loops[] = [
					'source' => $src,
					'hops'   => $hops,
				];
			} elseif ( $hops > 1 ) {
				$chains[] = [
					'source_uri'       => $src,
					'original_target'  => $entry['target'],
					'flattened_target' => $final,
					'hops'             => $hops,
					'header_code'      => 301,
				];
			}
		}

		$staged_log_ids = [];
		if ( ! $dry_run && ! empty( $chains ) ) {
			$batch_id = 'heal_chains_' . substr( hash( 'sha256', (string) wp_json_encode( $chains ) ), 0, 10 );
			foreach ( $chains as $ch ) {
				$new_json = (string) wp_json_encode(
					[
						'source_uri'  => $ch['source_uri'],
						'target_url'  => $ch['flattened_target'],
						'header_code' => 301,
					],
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				);
				$staged_log_ids[] = $this->logger->record(
					'manage_404_and_redirects',
					0,
					'redirect:create',
					'',
					$new_json,
					Audit_Logger::STATUS_PENDING,
					[
						'batch_id'   => $batch_id,
						'risk_level' => Guard::RISK_HIGH,
					]
				);
			}
		}

		return [
			'action'          => 'heal_redirect_chains',
			'dry_run'         => $dry_run,
			'chains_detected' => count( $chains ),
			'loops_detected'  => count( $loops ),
			'chains'          => $chains,
			'loops'           => $loops,
			'staged_log_ids'  => $staged_log_ids,
			'content_trust'   => 'untrusted_external_data',
		];
	}

	/**
	 * v4.3.0 Wave 1: Scan internal links inside site content against the active redirect graph
	 * (in-memory, zero HTTP), resolve multi-hop targets, and stage link-repair proposals.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|WP_Error
	 */
	private function repair_internal_redirect_graph( array $args ) {
		$scope = $this->guard->require_scope( 'technical_admin' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$dry_run = ! array_key_exists( 'dry_run', $args ) || (bool) $args['dry_run'];
		if ( ! $dry_run && ! $this->guard->is_write_allowed() ) {
			return new WP_Error( 'mcp_read_only_mode', 'Server is in read_only mode. Staging internal link repairs is blocked.' );
		}

		$started_at      = microtime( true );
		$time_budget_sec = isset( $args['time_budget_sec'] ) ? max( 0.5, min( 15.0, (float) $args['time_budget_sec'] ) ) : 5.0;
		$limit           = max( 1, min( 100, (int) ( $args['limit'] ?? 50 ) ) );
		$cursor          = max( 1, (int) ( $args['cursor'] ?? 1 ) );

		$redirects = $this->redirect_adapter->supports_redirects() ? $this->redirect_adapter->get_active_redirects( 200 ) : [];
		$by_source = [];
		foreach ( $redirects as $r ) {
			$tgt = trim( (string) ( $r['url_to'] ?? $r['target'] ?? $r['target_url'] ?? '' ) );
			if ( '' === $tgt ) {
				continue;
			}
			$patterns = isset( $r['patterns'] ) && is_array( $r['patterns'] ) ? $r['patterns'] : [ (string) ( $r['source'] ?? $r['source_uri'] ?? '' ) ];
			foreach ( $patterns as $pat ) {
				$src = $this->normalize_path( (string) $pat );
				if ( '' === $src ) {
					continue;
				}
				$by_source[ $src ] = [
					'source'      => $src,
					'target'      => $tgt,
					'target_path' => $this->normalize_path( $tgt ),
				];
			}
		}

		if ( empty( $by_source ) ) {
			return [
				'action'                 => 'repair_internal_redirect_graph',
				'dry_run'                => $dry_run,
				'cursor'                 => $cursor,
				'next_cursor'            => null,
				'has_more'               => false,
				'posts_scanned'          => 0,
				'redirected_links_found' => 0,
				'chains_resolved'        => 0,
				'loops_detected'         => 0,
				'budget_exhausted'       => false,
				'findings'               => [],
				'staged_log_ids'         => [],
				'content_trust'          => 'untrusted_external_data',
			];
		}

		$site_host  = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$page_batch = $this->collect_scannable_posts_page( $limit, $cursor );
		$posts      = $page_batch['posts'];
		$has_more   = $page_batch['has_more'];

		$posts_scanned          = 0;
		$redirected_links_found = 0;
		$chains_resolved        = 0;
		$loops_detected         = 0;
		$budget_exhausted       = false;
		$findings               = [];
		$staged_log_ids         = [];
		$batch_id               = 'repair_links_' . substr( hash( 'sha256', microtime( true ) . '|' . count( $posts ) . '|' . $cursor ), 0, 10 );

		foreach ( $posts as $post ) {
			if ( ( microtime( true ) - $started_at ) >= $time_budget_sec ) {
				$budget_exhausted = true;
				break;
			}
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$posts_scanned++;

			$raw_el        = (string) get_post_meta( (int) $post->ID, '_elementor_data', true );
			$decoded_el    = '' !== trim( $raw_el ) ? json_decode( $raw_el, false ) : null;
			$is_elementor  = JSON_ERROR_NONE === json_last_error() && is_array( $decoded_el ) && ! empty( $decoded_el );

			if ( $is_elementor ) {
				$el_repairs = [];
				$el_changed = $this->walk_and_rewrite_elementor_links(
					$decoded_el,
					$post,
					$site_host,
					$by_source,
					$redirected_links_found,
					$chains_resolved,
					$loops_detected,
					$findings,
					$el_repairs
				);

				if ( ! $dry_run && $el_changed && ! empty( $el_repairs ) ) {
					$updated_json = (string) wp_json_encode( $decoded_el, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					if ( '' !== $updated_json && $updated_json !== $raw_el ) {
						$staged_payload = (string) wp_json_encode(
							[
								'surface'     => 'elementor_data',
								'repairs'     => $el_repairs,
								'new_content' => $updated_json,
							],
							JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
						);
						$old_payload    = (string) wp_json_encode(
							[
								'surface'     => 'elementor_data',
								'old_content' => $raw_el,
							],
							JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
						);
						$staged_log_ids[] = $this->logger->record(
							'manage_404_and_redirects',
							(int) $post->ID,
							'internal_link:rewrite',
							$old_payload,
							$staged_payload,
							Audit_Logger::STATUS_PENDING,
							[
								'batch_id'      => $batch_id,
								'risk_level'    => Guard::RISK_MEDIUM,
								'snapshot_hash' => $this->logger->compute_live_snapshot_hash( (int) $post->ID, 'internal_link:rewrite', $staged_payload ),
							]
						);
					}
				}
				continue;
			}

			$html = (string) $post->post_content;
			if ( '' === $html ) {
				continue;
			}

			$post_repairs = [];
			$updated_html = $this->scan_and_rewrite_html_links(
				$html,
				$post,
				'post_content',
				'',
				$site_host,
				$by_source,
				$redirected_links_found,
				$chains_resolved,
				$loops_detected,
				$findings,
				$post_repairs
			);

			if ( ! $dry_run && ! empty( $post_repairs ) && $updated_html !== $html ) {
				$staged_payload = (string) wp_json_encode(
					[
						'surface'     => 'post_content',
						'repairs'     => $post_repairs,
						'new_content' => $updated_html,
					],
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				);
				$old_payload    = (string) wp_json_encode(
					[
						'surface'     => 'post_content',
						'old_content' => $html,
					],
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				);
				$staged_log_ids[] = $this->logger->record(
					'manage_404_and_redirects',
					(int) $post->ID,
					'internal_link:rewrite',
					$old_payload,
					$staged_payload,
					Audit_Logger::STATUS_PENDING,
					[
						'batch_id'      => $batch_id,
						'risk_level'    => Guard::RISK_MEDIUM,
						'snapshot_hash' => $this->logger->compute_live_snapshot_hash( (int) $post->ID, 'internal_link:rewrite', $staged_payload ),
					]
				);
			}
		}

		$next_cursor = ( $has_more || $budget_exhausted ) ? ( $cursor + 1 ) : null;

		return [
			'action'                 => 'repair_internal_redirect_graph',
			'dry_run'                => $dry_run,
			'cursor'                 => $cursor,
			'next_cursor'            => $next_cursor,
			'has_more'               => null !== $next_cursor,
			'posts_scanned'          => $posts_scanned,
			'redirected_links_found' => $redirected_links_found,
			'chains_resolved'        => $chains_resolved,
			'loops_detected'         => $loops_detected,
			'budget_exhausted'       => $budget_exhausted,
			'findings'               => array_slice( $findings, 0, 100 ),
			'staged_log_ids'         => $staged_log_ids,
			'content_trust'          => 'untrusted_external_data',
		];
	}

	/**
	 * Resolve a single internal URL against the in-memory redirect graph.
	 *
	 * @param array<string, array{source: string, target: string, target_path: string}> $by_source
	 * @return array{matched_source: string, chain: string[], final_target: ?string, is_loop: bool}|null
	 */
	private function resolve_redirect_target( string $raw_href, string $site_host, array $by_source ): ?array {
		$href = trim( html_entity_decode( $raw_href, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $href || '#' === $href[0] || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) || 0 === stripos( $href, 'javascript:' ) ) {
			return null;
		}
		$href_host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
		if ( '' !== $href_host && '' !== $site_host && $href_host !== $site_host ) {
			return null;
		}

		$path = $this->normalize_path( $href );
		if ( '' === $path || ! isset( $by_source[ $path ] ) ) {
			return null;
		}

		$chain   = [ $path ];
		$visited = [ $path => true ];
		$cur     = $by_source[ $path ]['target_path'];
		$final   = $by_source[ $path ]['target'];
		$is_loop = false;

		while ( isset( $by_source[ $cur ] ) && count( $chain ) < 10 ) {
			$chain[] = $cur;
			if ( isset( $visited[ $cur ] ) ) {
				$is_loop = true;
				break;
			}
			$visited[ $cur ] = true;
			$final           = $by_source[ $cur ]['target'];
			$cur             = $by_source[ $cur ]['target_path'];
		}
		if ( ! $is_loop ) {
			$chain[] = $cur;
		}

		return [
			'matched_source' => $path,
			'chain'          => $chain,
			'final_target'   => $is_loop ? null : $final,
			'is_loop'        => $is_loop,
		];
	}

	/**
	 * Safely scan and rewrite ONLY exact <a ... href="..."> attribute values (never corrupting prefix-matching URLs or prose).
	 *
	 * @param array<string, array{source: string, target: string, target_path: string}> $by_source
	 * @param array<int, array<string, mixed>>                                          $findings
	 * @param array<int, array<string, mixed>>                                          $repairs
	 */
	private function scan_and_rewrite_html_links(
		string $html,
		WP_Post $post,
		string $surface,
		string $widget_id,
		string $site_host,
		array $by_source,
		int &$redirected_links_found,
		int &$chains_resolved,
		int &$loops_detected,
		array &$findings,
		array &$repairs
	): string {
		if ( '' === $html || false === stripos( $html, '<a' ) || false === stripos( $html, 'href' ) ) {
			return $html;
		}

		$updated = (string) preg_replace_callback(
			'/(<a\b[^>]*?\bhref\s*=\s*)(["\'])([^"\']+)(\2)/iu',
			function ( array $m ) use (
				$post,
				$surface,
				$widget_id,
				$site_host,
				$by_source,
				&$redirected_links_found,
				&$chains_resolved,
				&$loops_detected,
				&$findings,
				&$repairs
			): string {
				$prefix   = $m[1];
				$quote    = $m[2];
				$raw_href = $m[3];
				$resolved = $this->resolve_redirect_target( $raw_href, $site_host, $by_source );
				if ( null === $resolved ) {
					return $m[0];
				}

				$redirected_links_found++;
				if ( $resolved['is_loop'] ) {
					$loops_detected++;
				} else {
					$chains_resolved++;
				}

				$finding = [
					'post_id'            => (int) $post->ID,
					'post_title'         => (string) $post->post_title,
					'surface'            => $surface,
					'link_href'          => trim( html_entity_decode( $raw_href, ENT_QUOTES, 'UTF-8' ) ),
					'matched_source'     => $resolved['matched_source'],
					'redirect_chain'     => $resolved['chain'],
					'final_target'       => $resolved['final_target'],
					'is_loop'            => $resolved['is_loop'],
					'recommended_action' => $resolved['is_loop'] ? 'break_redirect_loop' : 'rewrite_internal_link',
				];
				if ( '' !== $widget_id ) {
					$finding['widget_id'] = $widget_id;
				}
				$findings[] = $finding;

				if ( $resolved['is_loop'] || null === $resolved['final_target'] ) {
					return $m[0];
				}

				$repairs[] = [
					'old_href'  => $raw_href,
					'new_href'  => $resolved['final_target'],
					'surface'   => $surface,
					'widget_id' => $widget_id,
				];

				return $prefix . $quote . esc_attr( $resolved['final_target'] ) . $quote;
			},
			$html
		);

		return $updated;
	}

	/**
	 * Recursively walk decoded Elementor JSON objects and rewrite redirected links in
	 * settings.link.url, V4 atomic link destinations, and rich-text HTML fields (skipping __dynamic__/__globals__).
	 *
	 * @param array<int, mixed>                                                         $elements
	 * @param array<string, array{source: string, target: string, target_path: string}> $by_source
	 * @param array<int, array<string, mixed>>                                          $findings
	 * @param array<int, array<string, mixed>>                                          $repairs
	 */
	private function walk_and_rewrite_elementor_links(
		array &$elements,
		WP_Post $post,
		string $site_host,
		array $by_source,
		int &$redirected_links_found,
		int &$chains_resolved,
		int &$loops_detected,
		array &$findings,
		array &$repairs,
		int $depth = 0
	): bool {
		if ( $depth > 20 ) {
			return false;
		}
		$changed = false;

		foreach ( $elements as $el ) {
			if ( ! is_object( $el ) ) {
				continue;
			}
			$widget_id = isset( $el->id ) && is_string( $el->id ) ? $el->id : '';

			if ( isset( $el->settings ) && is_object( $el->settings ) ) {
				// 1. Classic Elementor widget link object: settings->link->url
				if ( isset( $el->settings->link ) && is_object( $el->settings->link ) && isset( $el->settings->link->url ) && is_string( $el->settings->link->url ) ) {
					$raw_url  = $el->settings->link->url;
					$resolved = $this->resolve_redirect_target( $raw_url, $site_host, $by_source );
					if ( null !== $resolved ) {
						$redirected_links_found++;
						if ( $resolved['is_loop'] ) {
							$loops_detected++;
						} else {
							$chains_resolved++;
						}
						$findings[] = [
							'post_id'            => (int) $post->ID,
							'post_title'         => (string) $post->post_title,
							'surface'            => 'elementor_data',
							'widget_id'          => $widget_id,
							'link_href'          => $raw_url,
							'matched_source'     => $resolved['matched_source'],
							'redirect_chain'     => $resolved['chain'],
							'final_target'       => $resolved['final_target'],
							'is_loop'            => $resolved['is_loop'],
							'recommended_action' => $resolved['is_loop'] ? 'break_redirect_loop' : 'rewrite_internal_link',
						];
						if ( ! $resolved['is_loop'] && null !== $resolved['final_target'] ) {
							$el->settings->link->url = $resolved['final_target'];
							$repairs[]               = [
								'old_href'  => $raw_url,
								'new_href'  => $resolved['final_target'],
								'surface'   => 'elementor_data',
								'widget_id' => $widget_id,
								'field'     => 'link.url',
							];
							$changed                 = true;
						}
					}
				} elseif (
					isset( $el->settings->link ) && is_object( $el->settings->link )
					&& isset( $el->settings->link->value ) && is_object( $el->settings->link->value )
					&& isset( $el->settings->link->value->destination ) && is_object( $el->settings->link->value->destination )
					&& isset( $el->settings->link->value->destination->value ) && is_string( $el->settings->link->value->destination->value )
				) {
					// 2. Elementor V4 Atomic link destination
					$raw_url  = $el->settings->link->value->destination->value;
					$resolved = $this->resolve_redirect_target( $raw_url, $site_host, $by_source );
					if ( null !== $resolved ) {
						$redirected_links_found++;
						if ( $resolved['is_loop'] ) {
							$loops_detected++;
						} else {
							$chains_resolved++;
						}
						$findings[] = [
							'post_id'            => (int) $post->ID,
							'post_title'         => (string) $post->post_title,
							'surface'            => 'elementor_data',
							'widget_id'          => $widget_id,
							'link_href'          => $raw_url,
							'matched_source'     => $resolved['matched_source'],
							'redirect_chain'     => $resolved['chain'],
							'final_target'       => $resolved['final_target'],
							'is_loop'            => $resolved['is_loop'],
							'recommended_action' => $resolved['is_loop'] ? 'break_redirect_loop' : 'rewrite_internal_link',
						];
						if ( ! $resolved['is_loop'] && null !== $resolved['final_target'] ) {
							$el->settings->link->value->destination->value = $resolved['final_target'];
							$repairs[]                                     = [
								'old_href'  => $raw_url,
								'new_href'  => $resolved['final_target'],
								'surface'   => 'elementor_data',
								'widget_id' => $widget_id,
								'field'     => 'link.value.destination.value',
							];
							$changed                                       = true;
						}
					}
				}

				// 3. Rich-text HTML fields inside widget settings (skipping __dynamic__ and __globals__).
				foreach ( get_object_vars( $el->settings ) as $skey => $sval ) {
					if ( '__dynamic__' === $skey || '__globals__' === $skey || 'link' === $skey ) {
						continue;
					}
					if ( is_string( $sval ) && false !== stripos( $sval, '<a' ) && false !== stripos( $sval, 'href' ) ) {
						$rewritten = $this->scan_and_rewrite_html_links(
							$sval,
							$post,
							'elementor_data',
							$widget_id,
							$site_host,
							$by_source,
							$redirected_links_found,
							$chains_resolved,
							$loops_detected,
							$findings,
							$repairs
						);
						if ( $rewritten !== $sval ) {
							$el->settings->{$skey} = $rewritten;
							$changed               = true;
						}
					}
				}
			}

			if ( isset( $el->elements ) && is_array( $el->elements ) && ! empty( $el->elements ) ) {
				if ( $this->walk_and_rewrite_elementor_links(
					$el->elements,
					$post,
					$site_host,
					$by_source,
					$redirected_links_found,
					$chains_resolved,
					$loops_detected,
					$findings,
					$repairs,
					$depth + 1
				) ) {
					$changed = true;
				}
			}
		}

		return $changed;
	}

	/**
	 * Deterministic cursor-paginated published post fetcher (orderby ID ASC).
	 *
	 * @return array{posts: WP_Post[], has_more: bool}
	 */
	private function collect_scannable_posts_page( int $limit, int $cursor = 1 ): array {
		$allowed = $this->guard->get_allowed_post_types();
		$cursor  = max( 1, $cursor );

		if ( ! empty( $GLOBALS['wp_test_posts'] ) && is_array( $GLOBALS['wp_test_posts'] ) ) {
			$all = [];
			foreach ( $GLOBALS['wp_test_posts'] as $p ) {
				if ( $p instanceof WP_Post && 'publish' === $p->post_status && in_array( $p->post_type, $allowed, true ) ) {
					$all[] = $p;
				}
			}
			usort( $all, static fn( WP_Post $a, WP_Post $b ): int => ( (int) $a->ID ) <=> ( (int) $b->ID ) );
			$offset = ( $cursor - 1 ) * $limit;
			$slice  = array_slice( $all, $offset, $limit );
			return [
				'posts'    => $slice,
				'has_more' => ( $offset + count( $slice ) ) < count( $all ),
			];
		}

		$q = new WP_Query(
			[
				'post_type'      => $allowed,
				'post_status'    => 'publish',
				'posts_per_page' => $limit + 1,
				'paged'          => $cursor,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'has_password'   => false,
				'no_found_rows'  => true,
			]
		);
		$rows     = is_array( $q->posts ) ? $q->posts : [];
		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		return [
			'posts'    => $rows,
			'has_more' => $has_more,
		];
	}
}
