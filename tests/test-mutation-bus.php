<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\Redirect_Adapter_Interface;
use WP_SEO_MCP\Helpers\Elementor_DOM_Helper;
use WP_SEO_MCP\Helpers\Path_Normalizer;
use WP_SEO_MCP\Integrations\Bulk_Job_Runner;
use WP_SEO_MCP\Mutations\Mutation_Bus;
use WP_SEO_MCP\Mutations\Mutation_Handler_Interface;
use WP_SEO_MCP\Security\Audit_Logger;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Redirects;

function run_mutation_bus_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [
			'edit_post'         => true,
			'edit_posts'        => true,
			'edit_others_posts' => true,
			'manage_options'    => true,
			'manage_categories' => true,
		],
	];
	wp_set_current_user( 1 );
	update_option(
		'wp_seo_mcp_settings',
		[
			'enabled'            => true,
			'bound_user_id'      => 1,
			'execution_mode'     => 'live_safe',
			'allowed_post_types' => [ 'post', 'page' ],
		]
	);

	$adapter = new Native_Adapter();
	$auth    = new Auth();
	$auth->set_client_context( 'tok_bus_test', [ 'read_only', 'meta_write', 'content_write', 'technical_admin' ] );
	$guard = new Guard( $auth );

	// In-memory mock Redirect_Adapter_Interface for deterministic redirect:create conflict tests.
	$mock_redir = new class implements Redirect_Adapter_Interface {
		public array $rules = [];
		public function get_provider_name(): string {
			return 'mock_redir';
		}
		public function supports_404_logs(): bool {
			return false;
		}
		public function get_404_logs( int $limit ): array {
			return [];
		}
		public function supports_redirects(): bool {
			return true;
		}
		public function get_active_redirects( int $limit = 200 ): array {
			$out = [];
			foreach ( $this->rules as $src => $rule ) {
				$out[] = [
					'id'          => 'ref_' . md5( $src ),
					'patterns'    => [ $src ],
					'url_to'      => (string) ( $rule['target_url'] ?? '' ),
					'header_code' => (int) ( $rule['header_code'] ?? 301 ),
				];
			}
			return $out;
		}
		public function redirect_exists( string $source_uri ): bool {
			return isset( $this->rules[ $source_uri ] );
		}
		public function insert_redirect( array $payload ) {
			$src = '/' . ltrim( (string) ( $payload['source_uri'] ?? '' ), '/' );
			$this->rules[ $src ] = $payload;
			return 'ref_' . md5( $src );
		}
		public function rollback_redirect( string $redirect_ref ): bool {
			foreach ( $this->rules as $src => $rule ) {
				if ( 'ref_' . md5( $src ) === $redirect_ref ) {
					unset( $this->rules[ $src ] );
					return true;
				}
			}
			return true;
		}
	};

	$logger = new Audit_Logger( $adapter, $auth, $mock_redir );
	$bus    = $logger->get_mutation_bus();

	// =========================================================================
	// 1. All 14+ field_keys resolved in Mutation_Bus + unknown key error
	// =========================================================================
	$all_field_keys = [
		'seo:title',
		'media:alt',
		'control:robots',
		'control:social',
		'control:featured_image',
		'term:seo',
		'elementor:widget',
		'elementor:link',
		'elementor:atomic',
		'elementor:alt_sync',
		'gutenberg:block',
		'gutenberg:alt_sync',
		'schema:override',
		'site:llms_txt',
		'link:insert',
		'redirect:create',
	];
	foreach ( $all_field_keys as $fk ) {
		test_assert_true(
			$bus->resolve( $fk ) instanceof Mutation_Handler_Interface,
			"Mutation_Bus resolves handler for '{$fk}'"
		);
	}
	test_assert_error_code(
		'mcp_unsupported_field_key',
		$bus->apply( 1, 'unknown:foo', '', 'bar' ),
		'Mutation_Bus returns mcp_unsupported_field_key for unknown field_key'
	);

	// =========================================================================
	// 2. Unified !$force rollback conflict & force=true on 5 newly covered keys
	// =========================================================================
	$GLOBALS['wp_test_posts'][901] = new WP_Post(
		[
			'ID'          => 901,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Conflict Test Post',
		]
	);

	// 2a. control:robots
	$adapter->update_robots( 901, [ 'noindex' ] );
	$id_robots = $logger->record(
		'manage_seo_controls',
		901,
		'control:robots',
		(string) wp_json_encode( [] ),
		(string) wp_json_encode( [ 'noindex' ] ),
		Audit_Logger::STATUS_APPLIED
	);
	$adapter->update_robots( 901, [] ); // Manual edit after log.
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_robots, false ), 'control:robots detects manual edit conflict when force=false' );
	test_assert_true( true === $logger->rollback( $id_robots, true ), 'control:robots rollback succeeds with force=true' );

	// 2b. control:social
	$adapter->update_social( 901, [ 'og_title' => 'AI OG Title' ] );
	$id_social = $logger->record(
		'manage_seo_controls',
		901,
		'control:social',
		(string) wp_json_encode( [ 'og_title' => 'Old OG Title' ] ),
		(string) wp_json_encode( [ 'og_title' => 'AI OG Title' ] ),
		Audit_Logger::STATUS_APPLIED
	);
	$adapter->update_social( 901, [ 'og_title' => 'Manual OG Title' ] );
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_social, false ), 'control:social detects manual edit conflict when force=false' );
	test_assert_true( true === $logger->rollback( $id_social, true ), 'control:social rollback succeeds with force=true' );
	test_assert_same( 'Old OG Title', (string) ( $adapter->get_social( 901 )['og_title'] ?? '' ), 'control:social restored old value on force=true' );

	// 2c. control:featured_image
	update_post_meta( 901, '_thumbnail_id', 555 );
	$id_thumb = $logger->record( 'manage_seo_controls', 901, 'control:featured_image', '111', '555', Audit_Logger::STATUS_APPLIED );
	update_post_meta( 901, '_thumbnail_id', 999 ); // Manual change.
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_thumb, false ), 'control:featured_image detects manual edit conflict when force=false' );
	test_assert_true( true === $logger->rollback( $id_thumb, true ), 'control:featured_image rollback succeeds with force=true' );
	test_assert_same( 111, (int) get_post_meta( 901, '_thumbnail_id', true ), 'control:featured_image restored old attachment_id on force=true' );

	// 2d. term:seo
	$GLOBALS['wp_test_terms'][88] = (object) [ 'term_id' => 88, 'taxonomy' => 'category', 'name' => 'News', 'slug' => 'news', 'description' => '' ];
	$adapter->update_term_seo( 88, 'category', [ 'seo_title' => 'AI Term Title' ] );
	$id_term = $logger->record(
		'manage_seo_controls',
		88,
		'term:seo',
		(string) wp_json_encode( [ 'taxonomy' => 'category', 'seo_title' => 'Old Term Title' ] ),
		(string) wp_json_encode( [ 'taxonomy' => 'category', 'seo_title' => 'AI Term Title' ] ),
		Audit_Logger::STATUS_APPLIED
	);
	$adapter->update_term_seo( 88, 'category', [ 'seo_title' => 'Manual Term Title' ] );
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_term, false ), 'term:seo detects manual edit conflict when force=false' );
	test_assert_true( true === $logger->rollback( $id_term, true ), 'term:seo rollback succeeds with force=true' );
	$term_after = $adapter->get_term_seo( 88, 'category' );
	test_assert_same( 'Old Term Title', (string) ( $term_after['seo_title'] ?? '' ), 'term:seo restored old title on force=true' );

	// 2e. redirect:create
	$redir_payload = [ 'source_uri' => '/old-promo', 'target_url' => 'https://example.com/new-promo', 'header_code' => 301 ];
	$ref           = $mock_redir->insert_redirect( $redir_payload );
	$id_redir      = $logger->record(
		'manage_404_and_redirects',
		0,
		'redirect:create',
		(string) $ref,
		(string) wp_json_encode( $redir_payload ),
		Audit_Logger::STATUS_APPLIED
	);
	unset( $mock_redir->rules['/old-promo'] ); // Admin manually deleted redirect.
	test_assert_error_code( 'mcp_rollback_conflict', $logger->rollback( $id_redir, false ), 'redirect:create detects missing/deleted rule conflict when force=false' );
	test_assert_true( true === $logger->rollback( $id_redir, true ), 'redirect:create rollback succeeds with force=true' );

	// =========================================================================
	// 3. Atomic DB Locks (applying / reverting / stepping) & try/finally Recovery
	// =========================================================================
	$adapter->update_field( 901, 'title', 'Live Title' );
	$id_lock_apply = $logger->record( 'update_seo_metadata', 901, 'seo:title', 'Live Title', 'New Title', Audit_Logger::STATUS_PENDING );
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $id_lock_apply ]['status'] = Audit_Logger::STATUS_APPLYING;
	test_assert_error_code( 'mcp_concurrent_mutation', $logger->apply_staged( $id_lock_apply ), 'apply_staged rejects concurrent applying row with mcp_concurrent_mutation' );

	$id_lock_rev = $logger->record( 'update_seo_metadata', 901, 'seo:title', 'Live Title', 'New Title', Audit_Logger::STATUS_APPLIED );
	$GLOBALS['wpdb']->tables[ $logger->get_table_name() ][ $id_lock_rev ]['status'] = Audit_Logger::STATUS_REVERTING;
	test_assert_error_code( 'mcp_concurrent_mutation', $logger->rollback( $id_lock_rev ), 'rollback rejects concurrent reverting row with mcp_concurrent_mutation' );

	// Exception recovery in apply_staged & rollback via try/finally.
	$throwing_handler = new class implements Mutation_Handler_Interface {
		public function supports( string $field_key ): bool {
			return 'seo:title' === $field_key;
		}
		public function required_capability( int $post_id, string $field_key ): array {
			return [ 'cap' => 'edit_post', 'object_id' => $post_id ];
		}
		public function compute_snapshot_hash( int $post_id, string $field_key, string $new_value_raw = '' ): string {
			return hash( 'sha256', 'fixed' );
		}
		public function apply( int $post_id, string $field_key, string $old_value, string $new_value ) {
			throw new \RuntimeException( 'Simulated apply crash' );
		}
		public function rollback( int $post_id, string $field_key, string $old_value, string $new_value, bool $force = false ) {
			throw new \RuntimeException( 'Simulated rollback crash' );
		}
	};
	$throw_logger = new Audit_Logger( $adapter, $auth, $mock_redir, new Mutation_Bus( [ $throwing_handler ] ) );

	$id_crash_apply = $throw_logger->record( 'update_seo_metadata', 901, 'seo:title', 'Live Title', 'Crash Title', Audit_Logger::STATUS_PENDING );
	$crash_apply_res = $throw_logger->apply_staged( $id_crash_apply );
	test_assert_error_code( 'mcp_apply_exception', $crash_apply_res, 'apply_staged catches exception cleanly' );
	$row_after_apply_crash = $throw_logger->get_log( $id_crash_apply );
	test_assert_same( Audit_Logger::STATUS_PENDING, $row_after_apply_crash['status'] ?? '', 'finally restores status to pending after apply exception' );

	$id_crash_rev = $throw_logger->record( 'update_seo_metadata', 901, 'seo:title', 'Live Title', 'Crash Title', Audit_Logger::STATUS_APPLIED );
	$crash_rev_res = $throw_logger->rollback( $id_crash_rev );
	test_assert_error_code( 'mcp_rollback_exception', $crash_rev_res, 'rollback catches exception cleanly' );
	$row_after_rev_crash = $throw_logger->get_log( $id_crash_rev );
	test_assert_same( Audit_Logger::STATUS_APPLIED, $row_after_rev_crash['status'] ?? '', 'finally restores status to applied after rollback exception' );

	// =========================================================================
	// 4. Idempotency (Audit_Logger + Bulk_Job_Runner Job & Item + stepping lock)
	// =========================================================================
	$id_idem_1 = $logger->record(
		'update_seo_metadata',
		901,
		'seo:title',
		'A',
		'B',
		Audit_Logger::STATUS_APPLIED,
		[ 'idempotency_key' => 'idem-req-001' ]
	);
	$found_idem = $logger->find_by_idempotency_key( 'idem-req-001' );
	test_assert_true( is_array( $found_idem ) && (int) $found_idem['id'] === $id_idem_1, 'find_by_idempotency_key returns active log entry' );

	$runner = new Bulk_Job_Runner( $guard, $adapter, $logger, $auth, $mock_redir );
	$job1   = $runner->create_job( Bulk_Job_Runner::JOB_BULK_META, [ [ 'post_id' => 901, 'title' => 'Bulk Title 1' ] ], false, 'job-idem-xyz' );
	$job2   = $runner->create_job( Bulk_Job_Runner::JOB_BULK_META, [ [ 'post_id' => 901, 'title' => 'Bulk Title 1' ] ], false, 'job-idem-xyz' );
	test_assert_same( $job1['batch_id'] ?? '', $job2['batch_id'] ?? '', 'create_job with same idempotency_key returns existing batch_id' );
	test_assert_true( ! empty( $job2['idempotent_replay'] ), 'create_job replay sets idempotent_replay=true' );

	// Stepping lock test.
	$batch_id = (string) $job1['batch_id'];
	foreach ( $GLOBALS['wpdb']->tables[ $runner->get_table_name() ] as &$jrow ) {
		if ( ( $jrow['batch_id'] ?? '' ) === $batch_id ) {
			$jrow['status'] = Bulk_Job_Runner::STATUS_STEPPING;
		}
	}
	unset( $jrow );
	test_assert_error_code( 'mcp_concurrent_job_step', $runner->run_step( $batch_id, 1 ), 'run_step rejects concurrent stepping job' );

	// Restore queued and test item-level idempotency replay.
	foreach ( $GLOBALS['wpdb']->tables[ $runner->get_table_name() ] as &$jrow ) {
		if ( ( $jrow['batch_id'] ?? '' ) === $batch_id ) {
			$jrow['status'] = Bulk_Job_Runner::STATUS_QUEUED;
		}
	}
	unset( $jrow );
	$pre_item_key = substr( hash( 'sha256', $batch_id . ':0' ), 0, 32 );
	$logger->record( 'manage_bulk_operations', 901, 'seo:title', 'X', 'Y', Audit_Logger::STATUS_APPLIED, [ 'idempotency_key' => $pre_item_key ] );
	$step_res = $runner->run_step( $batch_id, 1 );
	test_assert_same( 'skipped', $step_res['step_results'][0]['outcome'] ?? '', 'run_step skips item already recorded with same item idempotency_key' );
	test_assert_true( ! empty( $step_res['step_results'][0]['idempotent_replay'] ), 'run_step marks replayed item with idempotent_replay=true' );

	// =========================================================================
	// 5. Tool_Redirects::propose_redirect() duplicate active redirect check
	// =========================================================================
	$mock_redir->insert_redirect( [ 'source_uri' => '/existing-page', 'target_url' => 'https://example.com/dest', 'header_code' => 301 ] );
	$redir_tool = new Tool_Redirects( $guard, $logger, $mock_redir );
	$dup_res    = $redir_tool->handle(
		[
			'action'      => 'propose_redirect',
			'source_uri'  => '/existing-page/',
			'target_url'  => 'https://example.com/other',
			'header_code' => 301,
		]
	);
	test_assert_error_code( 'mcp_redirect_already_exists', $dup_res, 'Tool_Redirects::propose_redirect() rejects duplicate active redirect' );

	// =========================================================================
	// 6. Path_Normalizer & Elementor_DOM_Helper Unit Tests
	// =========================================================================
	$long_fa = str_repeat( 'سئو-', 100 ); // > 700 bytes.
	$cut_fa  = Path_Normalizer::utf8_substr( $long_fa, 15 );
	$is_utf8 = function_exists( 'mb_check_encoding' ) ? mb_check_encoding( $cut_fa, 'UTF-8' ) : ( 1 === preg_match( '//u', $cut_fa ) );
	test_assert_true( $is_utf8, 'Path_Normalizer::utf8_substr() preserves valid UTF-8 without mbstring dependency' );

	test_assert_true( Path_Normalizer::is_same_site_internal_url( '/blog/seo' ), 'Path_Normalizer allows relative internal path' );
	test_assert_true( Path_Normalizer::is_same_site_internal_url( 'https://example.com/blog/seo' ), 'Path_Normalizer allows same-site URL' );
	test_assert_true( ! Path_Normalizer::is_same_site_internal_url( 'https://evil.example.org/phish' ), 'Path_Normalizer blocks external domain URL' );

	// Elementor_DOM_Helper lossless {} preservation.
	$el_json = '[{"id":"sec1","elType":"section","settings":{},"elements":[{"id":"wid_h1","elType":"widget","widgetType":"heading","settings":{"title":"Old Heading","header_size":"h2"}}]}]';
	update_post_meta( 901, '_elementor_data', $el_json );
	test_assert_true(
		Elementor_DOM_Helper::update_widget_text( 901, [ 'widget_id' => 'wid_h1', 'field' => 'title', 'text' => 'New Heading' ] ),
		'Elementor_DOM_Helper::update_widget_text() succeeds'
	);
	$saved_el = (string) get_post_meta( 901, '_elementor_data', true );
	test_assert_true( false !== strpos( $saved_el, '"settings":{}' ), 'Elementor_DOM_Helper preserves empty JSON objects {} losslessly' );

	// =========================================================================
	// 7. Audit_Logger line count < 600 lines
	// =========================================================================
	$logger_lines = count( file( dirname( __DIR__ ) . '/includes/security/class-audit-logger.php' ) );
	test_assert_true( $logger_lines < 600, "Audit_Logger slimmed down below 600 lines (actual: {$logger_lines})" );
}
