<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Competitor_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Webhook_Dispatcher;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Competitor_Intelligence;
use WP_SEO_MCP\Tools\Tool_Rendered_Content;

function run_v400_competitor_intelligence_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true ],
	];
	wp_set_current_user( 1 );

	update_option( 'wp_seo_mcp_settings', [
		'enabled'            => true,
		'bound_user_id'      => 1,
		'execution_mode'     => 'live_safe',
		'allowed_post_types' => [ 'post', 'page' ],
	] );

	// Offline deterministic DNS resolver: public IP for test domains, private IP for internal hosts
	Webhook_Dispatcher::set_dns_resolver(
		static function ( string $host ): array {
			$h = strtolower( $host );
			if ( in_array( $h, [ 'internal.corp', 'metadata.google.internal' ], true ) ) {
				return [ '127.0.0.1' ];
			}
			return [ '93.184.216.34' ];
		}
	);

	$adapter       = new Native_Adapter();
	$auth          = new Auth();
	$guard         = new Guard( $auth, $adapter );
	$rendered_tool = new Tool_Rendered_Content( $guard, $adapter );
	$engine        = new Competitor_Intelligence_Engine( $guard, $adapter, $rendered_tool );
	$tool          = new Tool_Competitor_Intelligence( $guard, $engine );

	// 1. Tool registration & schema
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs       = $registry->get_definitions();
	$comp_def   = null;
	foreach ( $defs as $d ) {
		if ( 'analyze_competitors' === ( $d['name'] ?? '' ) ) {
			$comp_def = $d;
		}
	}
	test_assert_true( null !== $comp_def && true === ( $comp_def['annotations']['readOnlyHint'] ?? false ), 'V400.1: analyze_competitors registered as read_only tool' );

	// 2. SSRF blocking on initial URL
	$ssrf_http = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'http://competitor-a.com/page' ] );
	test_assert_true( is_wp_error( $ssrf_http ) && 'mcp_ssrf_blocked' === $ssrf_http->get_error_code(), 'V400.2: non-HTTPS URL blocked by SSRF guard' );

	$ssrf_local = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://127.0.0.1/admin' ] );
	test_assert_true( is_wp_error( $ssrf_local ) && 'mcp_ssrf_blocked' === $ssrf_local->get_error_code(), 'V400.3: loopback IP blocked by SSRF guard' );

	$ssrf_meta = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://169.254.169.254/latest/meta-data/' ] );
	test_assert_true( is_wp_error( $ssrf_meta ) && 'mcp_ssrf_blocked' === $ssrf_meta->get_error_code(), 'V400.4: cloud metadata IP blocked by SSRF guard' );

	// 3. Offline fetch filter for redirect SSRF, WAF, JS-shell, and valid competitors
	$fetch_calls = 0;
	$comp1_words = implode( ' ', array_fill( 0, 120, 'wordpress' ) );
	$comp2_words = implode( ' ', array_fill( 0, 140, 'caching' ) );

	add_filter(
		'wp_seo_mcp_competitor_fetch_response',
		static function ( $pre, string $url ) use ( &$fetch_calls, $comp1_words, $comp2_words ) {
			$fetch_calls++;
			if ( false !== strpos( $url, 'redir-loopback.com' ) ) {
				return [
					'code'    => 302,
					'headers' => [ 'Location' => 'http://127.0.0.1/secret' ],
					'body'    => '',
				];
			}
			if ( false !== strpos( $url, 'redir-metadata.com' ) ) {
				return [
					'code'    => 302,
					'headers' => [ 'Location' => 'http://169.254.169.254/latest/meta-data/' ],
					'body'    => '',
				];
			}
			if ( false !== strpos( $url, 'redir-proto-rel.com' ) ) {
				return [
					'code'    => 302,
					'headers' => [ 'Location' => '//127.0.0.1/internal' ],
					'body'    => '',
				];
			}
			if ( false !== strpos( $url, 'waf-site.com' ) ) {
				return [
					'code'    => 403,
					'headers' => [],
					'body'    => '<html><title>Attention Required! | Cloudflare</title><body>cf-browser-verification</body></html>',
				];
			}
			if ( false !== strpos( $url, 'spa-shell.com' ) ) {
				return [
					'code'    => 200,
					'headers' => [],
					'body'    => '<!DOCTYPE html><html><head><title>SPA</title></head><body><div id="__next"></div><script id="__NEXT_DATA__" type="application/json">{}</script><noscript>You need to enable JavaScript</noscript></body></html>',
				];
			}
			if ( false !== strpos( $url, 'comp1.com' ) ) {
				return [
					'code'    => 200,
					'headers' => [],
					'body'    => '<!DOCTYPE html><html><head><title>Comp 1 Guide</title><meta name="description" content="Comp 1 desc">'
						. '<script type="application/ld+json">{"@context":"https://schema.org","@type":"FAQPage"}</script></head>'
						. '<body><main><h1>WordPress Speed</h1><h2>How to configure Redis cache?</h2><h2>CDN Setup</h2>'
						. '<a href="https://comp1.com/about">About</a><a href="/pricing">Pricing</a><a href="https://other-site.com/ref">Ref</a>'
						. '<p>' . $comp1_words . '</p></main></body></html>',
				];
			}
			if ( false !== strpos( $url, 'comp2.com' ) ) {
				return [
					'code'    => 200,
					'headers' => [],
					'body'    => '<!DOCTYPE html><html><head><title>Comp 2 Guide</title>'
						. '<script type="application/ld+json">{"@context":"https://schema.org","@type":"HowTo"}</script></head>'
						. '<body><main><h1>Caching Guide</h1><h2>Object Cache Benchmark</h2><p>' . $comp2_words . '</p></main></body></html>',
				];
			}
			if ( false !== strpos( $url, 'comp3.com' ) || false !== strpos( $url, 'comp4.com' ) ) {
				return [
					'code'    => 200,
					'headers' => [],
					'body'    => '<!DOCTYPE html><html><head><title>Comp 3</title></head><body><main><h1>C3</h1><p>' . $comp1_words . '</p></main></body></html>',
				];
			}
			return $pre;
		},
		10,
		2
	);

	// 4. SSRF blocking on redirect targets
	$redir1 = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://redir-loopback.com/go' ] );
	test_assert_true( is_wp_error( $redir1 ) && 'mcp_ssrf_blocked' === $redir1->get_error_code(), 'V400.5: 302 redirect to 127.0.0.1 blocked by SSRF guard' );

	$redir2 = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://redir-metadata.com/go' ] );
	test_assert_true( is_wp_error( $redir2 ) && 'mcp_ssrf_blocked' === $redir2->get_error_code(), 'V400.6: 302 redirect to 169.254.169.254 blocked by SSRF guard' );

	// 5. WAF and JS-shell detection
	$waf = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://waf-site.com/article' ] );
	test_assert_true( ! is_wp_error( $waf ) && 'blocked_by_waf' === ( $waf['fetch_status'] ?? '' ), 'V400.7: Cloudflare/403 detected as blocked_by_waf' );
	test_assert_true( array_key_exists( 'word_count', $waf ) && null === $waf['word_count'], 'V400.8: blocked_by_waf does not report word_count=0' );

	$spa = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://spa-shell.com/app' ] );
	test_assert_true( ! is_wp_error( $spa ) && 'js_rendered_shell' === ( $spa['fetch_status'] ?? '' ), 'V400.9: SPA shell detected as js_rendered_shell' );
	test_assert_true( array_key_exists( 'word_count', $spa ) && null === $spa['word_count'], 'V400.10: js_rendered_shell does not report word_count=0' );

	// 6. 24h transient cache hit
	$c1_first = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://comp1.com/guide' ] );
	$calls_after_first = $fetch_calls;
	$c1_second = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://comp1.com/guide' ] );
	test_assert_true(
		! is_wp_error( $c1_first )
		&& 'ok' === ( $c1_first['fetch_status'] ?? '' )
		&& false === ( $c1_first['cached'] ?? true )
		&& true === ( $c1_second['cached'] ?? false )
		&& $calls_after_first === $fetch_calls,
		'V400.11: competitor inspect_url caches for 24h with 0 repeat fetches'
	);

	// 7. compare_with_post: gap detection (word count, headings, questions, schema) & max 3 URL cap
	$GLOBALS['wp_test_posts'][4001] = new WP_Post( [
		'ID'           => 4001,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'self-speed-guide',
		'post_title'   => 'Self Speed Guide',
		'post_content' => '<p>Short intro about WordPress speed.</p>',
	] );
	$self_html = '<!DOCTYPE html><html><head><title>Self Speed Guide</title>'
		. '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article"}</script></head>'
		. '<body><main><h1>WordPress Speed</h1><h2>Basic Intro</h2><p>Short intro about WordPress speed.</p></main></body></html>';
	$GLOBALS['wp_test_http_queue'][] = [
		'response' => [ 'code' => 200, 'message' => 'OK' ],
		'body'     => $self_html,
	];

	$cmp = $tool->handle( [
		'action'          => 'compare_with_post',
		'post_id'         => 4001,
		'competitor_urls' => [
			'https://comp1.com/guide',
			'https://comp2.com/cache',
			'https://waf-site.com/article',
			'https://comp4.com/extra', // should be truncated at MAX_COMPETITORS=3
		],
	] );
	test_assert_true( ! is_wp_error( $cmp ), 'V400.12: compare_with_post succeeds' );
	test_assert_same( 3, count( $cmp['competitors'] ?? [] ), 'V400.13: caps competitor_urls at MAX_COMPETITORS=3' );
	test_assert_same( 2, $cmp['gaps']['comparable_competitors'] ?? 0, 'V400.14: excludes WAF-blocked competitor from gap math' );
	test_assert_true( ( $cmp['gaps']['word_count_gap']['delta_vs_avg'] ?? 0 ) > 50, 'V400.15: computes word_count_gap delta' );
	test_assert_true( count( $cmp['gaps']['missing_headings'] ?? [] ) >= 3, 'V400.16: identifies missing H2/H3 headings from competitors' );
	test_assert_true( in_array( 'How to configure Redis cache?', $cmp['gaps']['question_gaps'] ?? [], true ), 'V400.17: extracts question_gaps from competitors' );
	test_assert_true(
		in_array( 'FAQPage', $cmp['gaps']['missing_schema_types'] ?? [], true )
		&& in_array( 'HowTo', $cmp['gaps']['missing_schema_types'] ?? [], true ),
		'V400.18: detects missing schema types (FAQPage, HowTo)'
	);
	test_assert_true( ! empty( $cmp['findings'] ) && 'untrusted_external_data' === ( $cmp['content_trust'] ?? '' ), 'V400.19: emits Finding_Formatter findings and content_trust' );

	// 8. Time budget enforcement in compare_with_post
	$budget_cmp = $engine->compare_with_post(
		4001,
		[ 'https://comp3.com/a', 'https://comp4.com/b' ],
		false,
		0.05
	);
	// Reset DNS resolver
	Webhook_Dispatcher::set_dns_resolver( null );

	test_assert_true( ! is_wp_error( $budget_cmp ) && isset( $budget_cmp['budget_exhausted'] ), 'V400.20: compare_with_post handles tight time_budget_sec cleanly' );

	// 9. Regression: protocol-relative redirect //127.0.0.1/ blocked & competitor own-host internal_links counted
	$redir3 = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://redir-proto-rel.com/go' ] );
	test_assert_true( is_wp_error( $redir3 ) && 'mcp_ssrf_blocked' === $redir3->get_error_code(), 'V400.21: protocol-relative redirect //127.0.0.1/ blocked by SSRF guard' );
	test_assert_same( 2, $c1_first['internal_links'] ?? -1, 'V400.22: counts competitor internal links using competitor host (comp1.com + relative)' );
	test_assert_same( 1, $c1_first['external_links'] ?? -1, 'V400.23: counts competitor external links using competitor host' );

	// 10. DNS Pinning (CURLOPT_RESOLVE) in Competitor_Intelligence_Engine::safe_fetch_with_redirects()
	unset( $GLOBALS['wp_test_filters']['wp_seo_mcp_competitor_fetch_response'] );
	Webhook_Dispatcher::set_dns_resolver(
		static fn( string $host ): array => 'pinned-comp.example.com' === $host ? [ '93.184.216.34' ] : [ '127.0.0.1' ]
	);
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[
			'response' => [ 'code' => 200, 'message' => 'OK' ],
			'headers'  => [],
			'body'     => '<!DOCTYPE html><html><head><title>Pinned Competitor</title></head><body><main><h1>Pinned Guide</h1><p>' . str_repeat( 'SEO pinning content test ', 25 ) . '</p></main></body></html>',
		],
	];
	$hooks_before_comp = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	$pinned_res        = $tool->handle( [ 'action' => 'inspect_url', 'url' => 'https://pinned-comp.example.com/guide', 'force_refresh' => true ] );
	$hooks_after_comp  = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	Webhook_Dispatcher::set_dns_resolver( null );

	test_assert_true( ! is_wp_error( $pinned_res ) && 'ok' === ( $pinned_res['fetch_status'] ?? '' ), 'V400.24: Competitor fetch succeeds through wp_remote_get with DNS pinning' );
	test_assert_same( [ 'pinned-comp.example.com:443:93.184.216.34' ], Webhook_Dispatcher::get_last_pinned_resolve(), 'V400.25: Competitor fetch pinned validated public IP via CURLOPT_RESOLVE' );
	test_assert_same( 1, (int) ( $GLOBALS['wp_test_http_calls'][0]['http_api_curl_hooks'] ?? 0 ) - $hooks_before_comp, 'V400.26: http_api_curl pinning hook was active during wp_remote_get' );
	test_assert_same( $hooks_before_comp, $hooks_after_comp, 'V400.27: http_api_curl pinning hook cleaned up after wp_remote_get' );
}
