<?php
declare(strict_types=1);

use WP_SEO_MCP\Adapters\Yoast_Adapter;
use WP_SEO_MCP\Adapters\Yoast_Redirect_Adapter;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Redirects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function run_mission8_yoast_sync_and_redirects_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'    => 1,
		'roles' => [ 'administrator' ],
		'caps'  => [ 'manage_options' => true, 'edit_others_posts' => true, 'edit_post' => true ],
	];
	wp_set_current_user( 1 );

	update_option(
		WP_SEO_MCP_OPTION_KEY,
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		],
		false
	);

	// =========================================================================
	// 1. F-09: Yoast SEO v14+ Indexables Sync (Official Watcher + Builder Fallback + Failure Isolation)
	// =========================================================================
	$GLOBALS['wp_test_yoast_sync_log'] = [
		'post_watcher'  => [],
		'term_watcher'  => [],
		'builder_calls' => [],
		'mode'          => 'watcher', // watcher | builder_fallback | throw
	];

	if ( ! class_exists( '\Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher' ) ) {
		eval(
			'namespace Yoast\WP\SEO\Integrations\Watchers;
			class Indexable_Post_Watcher {
				public function build_indexable( int $post_id ): void {
					$GLOBALS["wp_test_yoast_sync_log"]["post_watcher"][] = $post_id;
				}
			}
			class Indexable_Term_Watcher {
				public function build_indexable( int $term_id ): void {
					$GLOBALS["wp_test_yoast_sync_log"]["term_watcher"][] = $term_id;
				}
			}'
		);
	}
	if ( ! class_exists( '\Yoast\WP\SEO\Repositories\Indexable_Repository' ) ) {
		eval(
			'namespace Yoast\WP\SEO\Repositories;
			class Indexable_Repository {
				public function find_by_id_and_type( int $id, string $type, bool $auto_create = true ) {
					return (object) [ "object_id" => $id, "object_type" => $type ];
				}
			}'
		);
	}
	if ( ! class_exists( '\Yoast\WP\SEO\Builders\Indexable_Builder' ) ) {
		eval(
			'namespace Yoast\WP\SEO\Builders;
			class Indexable_Builder {
				public function build_for_id_and_type( int $id, string $type, $existing = null ) {
					$GLOBALS["wp_test_yoast_sync_log"]["builder_calls"][] = [ "id" => $id, "type" => $type, "had_existing" => is_object( $existing ) ];
					return $existing;
				}
			}'
		);
	}
	if ( ! function_exists( 'YoastSEO' ) ) {
		eval(
			'function YoastSEO() {
				$mode = $GLOBALS["wp_test_yoast_sync_log"]["mode"] ?? "watcher";
				if ( "throw" === $mode ) {
					throw new \RuntimeException( "Simulated Yoast container error" );
				}
				return (object) [
					"classes" => new class( $mode ) {
						private string $mode;
						public function __construct( string $mode ) { $this->mode = $mode; }
						public function get( string $class ) {
							$clean = ltrim( $class, "\\\\" );
							if ( "builder_fallback" === $this->mode && str_contains( $clean, "Watcher" ) ) {
								return null;
							}
							return class_exists( $class ) ? new $class() : null;
						}
					},
				];
			}'
		);
	}

	$GLOBALS['wp_test_posts'][8001] = new WP_Post(
		[
			'ID'          => 8001,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_name'   => 'yoast-indexable-test',
			'post_title'  => 'Yoast Indexable Post',
		]
	);
	$GLOBALS['wp_test_terms']['category'][81] = (object) [
		'term_id'     => 81,
		'taxonomy'    => 'category',
		'name'        => 'Yoast Cat',
		'slug'        => 'yoast-cat',
		'description' => 'Old desc',
		'count'       => 3,
	];

	$yoast = new Yoast_Adapter();
	$GLOBALS['wpdb']->queries_log = [];

	// 1a. update_field triggers Indexable_Post_Watcher::build_indexable (and deletes meta also syncs).
	test_assert_same( true, $yoast->update_field( 8001, 'title', 'New Yoast Title' ), 'M8.1: Yoast_Adapter::update_field saves title' );
	test_assert_same( [ 8001 ], $GLOBALS['wp_test_yoast_sync_log']['post_watcher'], 'M8.2: update_field triggers Yoast Indexable_Post_Watcher::build_indexable(8001)' );

	test_assert_same( true, $yoast->update_field( 8001, 'title', '' ), 'M8.3: Yoast_Adapter::update_field clears title' );
	test_assert_same( [ 8001, 8001 ], $GLOBALS['wp_test_yoast_sync_log']['post_watcher'], 'M8.4: Clearing a meta field also syncs post Indexable' );

	// 1b. update_robots triggers post Indexable sync.
	test_assert_same( true, $yoast->update_robots( 8001, [ 'noindex', 'nofollow' ] ), 'M8.5: Yoast_Adapter::update_robots updates directives' );
	test_assert_same( 3, count( $GLOBALS['wp_test_yoast_sync_log']['post_watcher'] ), 'M8.6: update_robots triggers post Indexable sync' );

	// 1c. update_social triggers post Indexable sync.
	test_assert_same( true, $yoast->update_social( 8001, [ 'og_title' => 'Yoast OG Title' ] ), 'M8.7: Yoast_Adapter::update_social updates OG title' );
	test_assert_same( 4, count( $GLOBALS['wp_test_yoast_sync_log']['post_watcher'] ), 'M8.8: update_social triggers post Indexable sync' );

	// 1d. update_term_seo triggers Indexable_Term_Watcher::build_indexable.
	test_assert_same( true, $yoast->update_term_seo( 81, 'category', [ 'seo_title' => 'Cat SEO Title' ] ), 'M8.9: Yoast_Adapter::update_term_seo updates term meta' );
	test_assert_same( [ 81 ], $GLOBALS['wp_test_yoast_sync_log']['term_watcher'], 'M8.10: update_term_seo triggers Yoast Indexable_Term_Watcher::build_indexable(81)' );

	// 1e. Fallback to Indexable_Repository + Indexable_Builder when Watcher is unavailable.
	$GLOBALS['wp_test_yoast_sync_log']['mode'] = 'builder_fallback';
	test_assert_same( true, $yoast->sync_post_indexable( 8001 ), 'M8.11: sync_post_indexable falls back to Indexable_Repository + Indexable_Builder' );
	test_assert_same( 1, count( $GLOBALS['wp_test_yoast_sync_log']['builder_calls'] ), 'M8.12: Builder fallback called once for post 8001' );
	test_assert_same( 'post', $GLOBALS['wp_test_yoast_sync_log']['builder_calls'][0]['type'] ?? '', 'M8.13: Builder fallback received object_type=post' );

	// 1f. Exception isolation: Yoast container error never fails the meta save.
	$GLOBALS['wp_test_yoast_sync_log']['mode'] = 'throw';
	test_assert_same( true, $yoast->update_field( 8001, 'description', 'Safe Desc Despite Yoast Throw' ), 'M8.14: Meta update still succeeds even if YoastSEO() throws' );
	test_assert_same( 'Safe Desc Despite Yoast Throw', $yoast->get_field( 8001, 'description' ), 'M8.15: Persisted meta value intact after Yoast sync exception' );

	// 1g. Zero raw SQL touches to yoast_indexable table.
	$raw_yoast_sql = array_filter( $GLOBALS['wpdb']->queries_log, static fn( $q ): bool => false !== stripos( (string) $q, 'yoast_indexable' ) );
	test_assert_same( 0, count( $raw_yoast_sql ), 'M8.16: Zero raw SQL queries written against yoast_indexable table' );

	// =========================================================================
	// 2. F-18: Yoast_Redirect_Adapter via WPSEO_Redirect_Manager
	// =========================================================================
	$GLOBALS['wp_test_yoast_mgr_state'] = [
		'redirects'    => [],
		'export_count' => 0,
	];

	if ( ! class_exists( '\WPSEO_Redirect' ) ) {
		eval(
			'class WPSEO_Redirect {
				private string $origin;
				private string $target;
				private int $type;
				private string $format;
				public function __construct( string $origin, string $target = "", int $type = 301, string $format = "plain" ) {
					$this->origin = $origin;
					$this->target = $target;
					$this->type   = $type;
					$this->format = $format;
				}
				public function get_origin(): string { return $this->origin; }
				public function get_target(): string { return $this->target; }
				public function get_type(): int { return $this->type; }
				public function get_format(): string { return $this->format; }
			}'
		);
	}
	if ( ! class_exists( '\WPSEO_Redirect_Manager' ) ) {
		eval(
			'class WPSEO_Redirect_Manager {
				public function __construct( string $format = "plain" ) {}
				public function get_redirects(): array {
					return array_values( $GLOBALS["wp_test_yoast_mgr_state"]["redirects"] );
				}
				public function create_redirect( WPSEO_Redirect $redirect ): bool {
					$key = ltrim( $redirect->get_origin(), "/" );
					if ( isset( $GLOBALS["wp_test_yoast_mgr_state"]["redirects"][ $key ] ) ) {
						return false;
					}
					$GLOBALS["wp_test_yoast_mgr_state"]["redirects"][ $key ] = $redirect;
					$GLOBALS["wp_test_yoast_mgr_state"]["export_count"]++;
					return true;
				}
				public function delete_redirects( array $redirects ): bool {
					$removed = false;
					foreach ( $redirects as $r ) {
						$key = ltrim( $r->get_origin(), "/" );
						if ( isset( $GLOBALS["wp_test_yoast_mgr_state"]["redirects"][ $key ] ) ) {
							unset( $GLOBALS["wp_test_yoast_mgr_state"]["redirects"][ $key ] );
							$removed = true;
						}
					}
					if ( $removed ) {
						$GLOBALS["wp_test_yoast_mgr_state"]["export_count"]++;
					}
					return $removed;
				}
			}'
		);
	}

	delete_option( 'wpseo-premium-redirects-base' );
	$y_redir = new Yoast_Redirect_Adapter();
	test_assert_same( true, $y_redir->supports_redirects(), 'M8.17: supports_redirects() detects WPSEO_Redirect_Manager without legacy option' );

	// Insert redirect via WPSEO_Redirect_Manager (triggers Yoast export, does NOT bypass manager to raw option).
	$ins = $y_redir->insert_redirect( [ 'source_uri' => '/legacy-yoast-page', 'target_url' => 'https://example.com/new-page', 'header_code' => 301 ] );
	test_assert_same( 'legacy-yoast-page', $ins, 'M8.18: insert_redirect returns origin ref via WPSEO_Redirect_Manager' );
	test_assert_same( 1, $GLOBALS['wp_test_yoast_mgr_state']['export_count'], 'M8.19: WPSEO_Redirect_Manager::create_redirect triggered Yoast export' );
	test_assert_same( false, get_option( 'wpseo-premium-redirects-base', false ), 'M8.20: Raw wpseo-premium-redirects-base option was NOT bypassed directly' );
	test_assert_same( true, $y_redir->redirect_exists( '/legacy-yoast-page' ), 'M8.21: redirect_exists reads from WPSEO_Redirect_Manager::get_redirects()' );

	// Duplicate insert rejected cleanly by WPSEO_Redirect_Manager.
	$dup_err = $y_redir->insert_redirect( [ 'source_uri' => '/legacy-yoast-page', 'target_url' => 'https://example.com/other', 'header_code' => 301 ] );
	test_assert_error_code( 'mcp_yoast_redirect_failed', $dup_err, 'M8.22: Duplicate redirect rejected by WPSEO_Redirect_Manager returns WP_Error' );

	// 410 Gone redirect passes empty target to WPSEO_Redirect.
	$ins_410 = $y_redir->insert_redirect( [ 'source_uri' => '/deleted-promo', 'target_url' => 'https://example.com/ignored', 'header_code' => 410 ] );
	test_assert_same( 'deleted-promo', $ins_410, 'M8.23: 410 Gone redirect succeeds via WPSEO_Redirect_Manager' );
	$active_rules = $y_redir->get_active_redirects( 50 );
	$rule_410     = array_values( array_filter( $active_rules, static fn( array $r ): bool => 'deleted-promo' === ( $r['id'] ?? '' ) ) );
	test_assert_same( '', $rule_410[0]['url_to'] ?? 'non-empty', 'M8.24: 410 redirect stores empty target URL' );
	test_assert_same( 410, (int) ( $rule_410[0]['header_code'] ?? 0 ), 'M8.25: 410 redirect preserves header_code=410' );

	// Rollback via WPSEO_Redirect_Manager::delete_redirects() + re-export.
	test_assert_same( true, $y_redir->rollback_redirect( 'legacy-yoast-page' ), 'M8.26: rollback_redirect deletes rule via WPSEO_Redirect_Manager' );
	test_assert_same( false, $y_redir->redirect_exists( '/legacy-yoast-page' ), 'M8.27: Rolled back redirect no longer exists in manager' );
	test_assert_same( false, $y_redir->rollback_redirect( 'nonexistent-origin' ), 'M8.28: Rolling back nonexistent origin returns false' );

	// Full Tool_Redirects + Audit_Logger integration with WPSEO_Redirect_Manager.
	$auth       = new Auth();
	$guard      = new Guard( $auth );
	$logger     = new Audit_Logger( $yoast, $auth, $y_redir );
	$tool_redir = new Tool_Redirects( $guard, $logger, $y_redir );
	$prop       = $tool_redir->handle( [ 'action' => 'propose_redirect', 'source_uri' => '/m8-tool-old', 'target_url' => 'https://example.com/m8-tool-new', 'header_code' => 301 ] );
	test_assert_same( 'applied', $prop['status'] ?? '', 'M8.29: Tool_Redirects applies redirect through WPSEO_Redirect_Manager' );
	test_assert_same( true, $y_redir->redirect_exists( '/m8-tool-old' ), 'M8.30: Tool_Redirects rule persisted in WPSEO_Redirect_Manager' );
	test_assert_same( true, $logger->rollback( (int) ( $prop['log_id'] ?? 0 ) ), 'M8.31: Audit_Logger rolls back Tool_Redirects rule via WPSEO_Redirect_Manager' );
	test_assert_same( false, $y_redir->redirect_exists( '/m8-tool-old' ), 'M8.32: Rule removed from WPSEO_Redirect_Manager after Audit_Logger rollback' );
}
