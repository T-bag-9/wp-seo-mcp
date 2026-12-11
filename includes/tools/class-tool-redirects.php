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
						'enum'        => [ 'inspect_404', 'audit_redirects', 'propose_redirect', 'propose_bulk_redirects' ],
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
						'description' => 'Max 404 log entries for inspect_404 (default: 20, max: 50).',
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

			default:
				return new WP_Error( 'mcp_invalid_action', 'Invalid action. Use inspect_404, audit_redirects, propose_redirect, or propose_bulk_redirects.' );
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

		foreach ( $rows as $row ) {
			$uri         = (string) ( $row['uri'] ?? '' );
			$suggestions = $this->suggest_targets_for_uri( $uri, $candidates );

			$items[] = [
				'uri'               => $uri,
				'times_accessed'    => (int) ( $row['times_accessed'] ?? 0 ),
				'last_accessed'     => (string) ( $row['last_accessed'] ?? '' ),
				'suggested_targets' => $suggestions,
			];
		}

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
}
