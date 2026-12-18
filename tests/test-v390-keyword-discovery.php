<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Integrations\Content_Indexer;
use WP_SEO_MCP\Integrations\GSC_Store;
use WP_SEO_MCP\Integrations\Keyword_Intelligence_Engine;
use WP_SEO_MCP\Integrations\Preflight_Analyzer;
use WP_SEO_MCP\MCP\Tool_Registry;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Keyword_Research;

function run_v390_keyword_discovery_tests(): void {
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

	$adapter   = new Native_Adapter();
	$auth      = new Auth();
	$guard     = new Guard( $auth, $adapter );
	$indexer   = new Content_Indexer( $guard, $adapter );
	$gsc_store = new GSC_Store();
	$preflight = new Preflight_Analyzer( $adapter, $guard, $indexer, $gsc_store );

	// Seed posts for Preflight + GSC opportunity mapping
	$GLOBALS['wp_test_posts'][2001] = new WP_Post( [
		'ID'           => 2001,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'wordpress-seo-checklist',
		'post_title'   => 'چک لیست سئو وردپرس',
		'post_content' => 'چک لیست سئو وردپرس و بهینه سازی سرعت سایت برای گوگل',
	] );
	$indexer->index_post( $GLOBALS['wp_test_posts'][2001], true );

	$GLOBALS['wp_test_posts'][2002] = new WP_Post( [
		'ID'           => 2002,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'best-cache-plugin-1',
		'post_title'   => 'بهترین افزونه کش وردپرس',
		'post_content' => 'مقایسه بهترین افزونه کش وردپرس برای افزایش سرعت',
	] );
	$indexer->index_post( $GLOBALS['wp_test_posts'][2002], true );

	$GLOBALS['wp_test_posts'][2003] = new WP_Post( [
		'ID'           => 2003,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => 'best-cache-plugin-2',
		'post_title'   => 'معرفی بهترین افزونه کش وردپرس',
		'post_content' => 'بررسی بهترین افزونه کش وردپرس و تنظیمات آن',
	] );
	$indexer->index_post( $GLOBALS['wp_test_posts'][2003], true );

	global $wpdb;
	$today = gmdate( 'Y-m-d', time() - 86400 );
	// High impressions + low CTR => optimize_meta
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 2001,
		'page_url'       => 'https://example.com/wordpress-seo-checklist',
		'query_text'     => 'چک لیست سئو وردپرس',
		'clicks'         => 5,
		'impressions'    => 1000,
		'ctr'            => 0.5,
		'position'       => 8.2,
	] );

	// Split URLs in GSC => resolve_cannibalization
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 2002,
		'page_url'       => 'https://example.com/best-cache-plugin-1',
		'query_text'     => 'افزونه کش وردپرس',
		'clicks'         => 20,
		'impressions'    => 500,
		'ctr'            => 4.0,
		'position'       => 11.0,
	] );
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 2003,
		'page_url'       => 'https://example.com/best-cache-plugin-2',
		'query_text'     => 'افزونه کش وردپرس',
		'clicks'         => 10,
		'impressions'    => 400,
		'ctr'            => 2.5,
		'position'       => 14.0,
	] );

	$engine = new Keyword_Intelligence_Engine( $gsc_store, $indexer, $adapter, $preflight );
	$tool   = new Tool_Keyword_Research( $guard, $engine );

	// 1. Schema check (providers, mode, cursor registered)
	$registry = new Tool_Registry();
	$tool->register( $registry );
	$defs       = $registry->get_definitions();
	$kw_schema  = [];
	foreach ( $defs as $d ) {
		if ( 'research_keywords' === ( $d['name'] ?? '' ) ) {
			$kw_schema = (array) ( $d['inputSchema']['properties'] ?? [] );
		}
	}
	test_assert_true(
		isset( $kw_schema['providers'], $kw_schema['mode'], $kw_schema['cursor'] ),
		'V390.1: research_keywords schema exposes providers, mode, and cursor'
	);

	// 2. Multi-provider (google, youtube, bing) + questions mode (fa & en)
	$seen_urls   = [];
	$cb_calls    = [];
	$filter_mode = 'normal';
	add_filter(
		'wp_seo_mcp_keyword_suggest_response',
		static function ( $resp, string $url, string $query, string $provider ) use ( &$seen_urls, &$cb_calls, &$filter_mode ) {
			if ( 'circuit_breaker' === $filter_mode ) {
				$cb_calls[] = $provider;
				if ( 'youtube' === $provider ) {
					return new WP_Error( 'http_429', 'Rate limited by YouTube Suggest' );
				}
				return [ $query . ' ok' ];
			}
			if ( 'slow' === $filter_mode ) {
				usleep( 35000 ); // 35ms per call
				return [ $query . ' slow' ];
			}
			$seen_urls[] = [ 'provider' => $provider, 'url' => $url, 'query' => $query ];
			if ( 'youtube' === $provider ) {
				return [ $query . ' ویدیو' ];
			}
			if ( 'bing' === $provider ) {
				return [ $query . ' bing' ];
			}
			return [ $query . ' کامل' ];
		},
		10,
		4
	);

	$q_fa = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'سئو وردپرس',
		'lang'      => 'fa',
		'mode'      => 'questions',
		'providers' => [ 'google', 'youtube', 'bing' ],
	] );
	test_assert_true( ! is_wp_error( $q_fa ), 'V390.2: Persian questions discovery succeeds' );
	test_assert_same( 'questions', $q_fa['mode'] ?? '', 'V390.3: mode echoed as questions' );
	test_assert_same( [ 'google', 'youtube', 'bing' ], $q_fa['providers_used'] ?? [], 'V390.4: all 3 providers used' );
	test_assert_same( 8, $q_fa['network_requests'] ?? -1, 'V390.5: respects MAX_NETWORK_REQUESTS_PER_CALL=8' );
	test_assert_same( 8, $q_fa['next_cursor'] ?? -1, 'V390.6: returns next_cursor=8 for continuation' );
	test_assert_true( ! empty( $q_fa['question_keywords'] ), 'V390.7: extracts question_keywords' );
	test_assert_true( true === ( $q_fa['data_transparency']['autocomplete_is_not_search_volume'] ?? false ), 'V390.8: includes data_transparency disclaimer' );
	test_assert_same( 'untrusted_external_data', $q_fa['content_trust'] ?? '', 'V390.9: preserves content_trust=untrusted_external_data' );

	// Cursor=8 reaches youtube (indices 11..15) and cursor=22 reaches bing (indices 22..29)
	$q_fa_p2 = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'سئو وردپرس',
		'lang'      => 'fa',
		'mode'      => 'questions',
		'providers' => [ 'google', 'youtube', 'bing' ],
		'cursor'    => 8,
	] );
	$q_fa_p3 = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'سئو وردپرس',
		'lang'      => 'fa',
		'mode'      => 'questions',
		'providers' => [ 'google', 'youtube', 'bing' ],
		'cursor'    => 22,
	] );
	$has_yt_ds   = false;
	$has_bing_ep = false;
	foreach ( $seen_urls as $entry ) {
		if ( 'youtube' === $entry['provider'] && false !== strpos( $entry['url'], 'ds=yt' ) ) {
			$has_yt_ds = true;
		}
		if ( 'bing' === $entry['provider'] && false !== strpos( $entry['url'], 'api.bing.com/osjson.aspx' ) ) {
			$has_bing_ep = true;
		}
	}
	test_assert_true( ! is_wp_error( $q_fa_p2 ) && ! is_wp_error( $q_fa_p3 ) && $has_yt_ds && $has_bing_ep, 'V390.10: cursor pagination reaches youtube (ds=yt) and bing (osjson.aspx)' );

	// 3. Sub-cache hit check: re-running cursor=0 should make 0 network requests and hit subcache
	$calls_before = count( $seen_urls );
	$q_fa_cached  = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'سئو وردپرس',
		'lang'      => 'fa',
		'mode'      => 'questions',
		'providers' => [ 'google' ],
		'cursor'    => 0,
	] );
	test_assert_true(
		! is_wp_error( $q_fa_cached )
		&& 0 === ( $q_fa_cached['network_requests'] ?? -1 )
		&& ( $q_fa_cached['subcache_hits'] ?? 0 ) >= 8
		&& true === ( $q_fa_cached['cache_hit'] ?? false )
		&& $calls_before === count( $seen_urls ),
		'V390.11: sub-cache serves all cached provider+lang+query items with 0 network requests'
	);

	// 4. Alphabetical mode (fa & en)
	$alpha_en = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'wordpress seo',
		'lang'      => 'en',
		'mode'      => 'alphabetical',
		'providers' => [ 'google' ],
	] );
	test_assert_true( ! is_wp_error( $alpha_en ) && 27 === ( $alpha_en['total_queue_size'] ?? 0 ), 'V390.12: English alphabetical mode builds 27-query queue (seed + a..z)' );

	$alpha_fa = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'طراحی سایت',
		'lang'      => 'fa',
		'mode'      => 'alphabetical',
		'providers' => [ 'google' ],
	] );
	test_assert_true( ! is_wp_error( $alpha_fa ) && 33 === ( $alpha_fa['total_queue_size'] ?? 0 ), 'V390.13: Persian alphabetical mode builds 33-query queue (seed + 32 Persian letters)' );

	// 5. Circuit breaker on 429
	$filter_mode = 'circuit_breaker';

	$cb_res1 = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'cb_test_seed',
		'lang'      => 'en',
		'mode'      => 'modifiers',
		'providers' => [ 'youtube', 'bing' ],
		'use_cache' => false,
	] );
	test_assert_same( 'cooldown', $cb_res1['provider_health']['youtube']['status'] ?? '', 'V390.14: 429 triggers 15-min circuit breaker cooldown on youtube' );
	test_assert_same( 'healthy', $cb_res1['provider_health']['bing']['status'] ?? '', 'V390.15: healthy provider stays healthy' );

	$yt_calls_before = count( array_filter( $cb_calls, static fn( string $p ): bool => 'youtube' === $p ) );
	$cb_res2         = $tool->handle( [
		'action'    => 'expand_seed',
		'seed'      => 'cb_test_seed_2',
		'lang'      => 'en',
		'mode'      => 'modifiers',
		'providers' => [ 'youtube', 'bing' ],
		'use_cache' => false,
	] );
	$yt_calls_after  = count( array_filter( $cb_calls, static fn( string $p ): bool => 'youtube' === $p ) );
	test_assert_same( $yt_calls_before, $yt_calls_after, 'V390.16: cooled-down provider is skipped without network calls' );
	test_assert_same( 'cooldown', $cb_res2['provider_health']['youtube']['status'] ?? '', 'V390.17: provider_health reports cooldown on subsequent call' );

	// 6. recommended_action, action_reason, confidence via cluster_and_map (GSC_Store + Preflight_Analyzer)
	$filter_mode = 'normal';
	$opp = $tool->handle( [
		'action'   => 'cluster_and_map',
		'keywords' => [
			'چک لیست سئو وردپرس',
			'افزونه کش وردپرس',
			'آموزش داکر پیشرفته ۲۰۲۶',
		],
	] );
	test_assert_true( ! is_wp_error( $opp ) && 3 === ( $opp['total_clusters'] ?? 0 ), 'V390.18: cluster_and_map processes 3 opportunity clusters' );
	$opp_by_kw = [];
	foreach ( (array) ( $opp['clusters'] ?? [] ) as $cl ) {
		$opp_by_kw[ (string) $cl['pillar_keyword'] ] = $cl;
	}
	test_assert_same( 'optimize_meta', $opp_by_kw['چک لیست سئو وردپرس']['recommended_action'] ?? '', 'V390.19: high-impression low-CTR existing page gets optimize_meta' );
	test_assert_same( 'high', $opp_by_kw['چک لیست سئو وردپرس']['confidence'] ?? '', 'V390.20: GSC-backed recommendation has high confidence' );
	test_assert_same( 'resolve_cannibalization', $opp_by_kw['افزونه کش وردپرس']['recommended_action'] ?? '', 'V390.21: multi-URL GSC split gets resolve_cannibalization' );
	test_assert_same( 'create_new_page', $opp_by_kw['آموزش داکر پیشرفته ۲۰۲۶']['recommended_action'] ?? '', 'V390.22: unmatched topic gets create_new_page' );
	test_assert_true( ! empty( $opp_by_kw['چک لیست سئو وردپرس']['action_reason'] ), 'V390.23: action_reason is populated' );

	// 7. Time budget enforcement
	$filter_mode = 'slow';
	$budget_res  = $engine->expand_seed( [
		'seed'            => 'budget_seed',
		'lang'            => 'en',
		'mode'            => 'alphabetical',
		'providers'       => [ 'google' ],
		'use_cache'       => false,
		'time_budget_sec' => 0.05,
	] );
	$filter_mode = 'normal';

	test_assert_true(
		! is_wp_error( $budget_res )
		&& true === ( $budget_res['budget_exhausted'] ?? false )
		&& null !== ( $budget_res['next_cursor'] ?? null ),
		'V390.24: time_budget_sec stops loop cleanly with budget_exhausted=true and next_cursor'
	);

	// 8. Regression: GSC single-URL / single-post_id match without Preflight_Analyzer match still recommends optimize_meta / strengthen_existing_page
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 2099,
		'page_url'       => 'https://example.com/woo-db-tuning',
		'query_text'     => 'بهینه سازی دیتابیس ووکامرس',
		'clicks'         => 2,
		'impressions'    => 800,
		'ctr'            => 0.25,
		'position'       => 9.5,
	] );
	$wpdb->insert( $gsc_store->get_table_name(), [
		'dimension_type' => 'page_query',
		'search_scope'   => 'web',
		'metric_date'    => $today,
		'post_id'        => 2098,
		'page_url'       => 'https://example.com/redis-object-cache',
		'query_text'     => 'تنظیم ردیس آبجکت کش',
		'clicks'         => 50,
		'impressions'    => 1000,
		'ctr'            => 5.0,
		'position'       => 22.0,
	] );
	$gsc_only = $tool->handle( [
		'action'   => 'cluster_and_map',
		'keywords' => [
			'بهینه سازی دیتابیس ووکامرس',
			'تنظیم ردیس آبجکت کش',
		],
	] );
	$gsc_only_map = [];
	foreach ( (array) ( $gsc_only['clusters'] ?? [] ) as $cl ) {
		$gsc_only_map[ (string) $cl['pillar_keyword'] ] = $cl;
	}
	test_assert_same( 'optimize_meta', $gsc_only_map['بهینه سازی دیتابیس ووکامرس']['recommended_action'] ?? '', 'V390.25: GSC-only single-URL low-CTR query recommends optimize_meta (not create_new_page)' );
	test_assert_same( 'strengthen_existing_page', $gsc_only_map['تنظیم ردیس آبجکت کش']['recommended_action'] ?? '', 'V390.26: GSC-only single-URL deep-position query recommends strengthen_existing_page' );

	// DNS Pinning (CURLOPT_RESOLVE) in Keyword_Intelligence_Engine::fetch_suggestions_for_provider()
	unset( $GLOBALS['wp_test_filters']['wp_seo_mcp_keyword_suggest_response'] );
	\WP_SEO_MCP\Integrations\Webhook_Dispatcher::set_dns_resolver(
		static fn( string $host ): array => [ '142.250.185.78' ]
	);
	$GLOBALS['wp_test_http_calls'] = [];
	$GLOBALS['wp_test_http_queue'] = [
		[ 'response' => [ 'code' => 200 ], 'body' => '["pinned seed",["pinned seed alpha","pinned seed beta"]]' ],
	];
	$hooks_before_kw = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	$kw_pinned       = $tool->handle( [ 'action' => 'expand_seed', 'seed' => 'pinned seed', 'providers' => [ 'google' ], 'modifiers' => [] ] );
	$hooks_after_kw  = count( $GLOBALS['wp_test_actions']['http_api_curl'] ?? [] );
	\WP_SEO_MCP\Integrations\Webhook_Dispatcher::set_dns_resolver( null );

	test_assert_true( ! is_wp_error( $kw_pinned ) && ! empty( $GLOBALS['wp_test_http_calls'] ), 'V390.27: Keyword suggestion fetch succeeds via wp_remote_get with DNS pinning' );
	test_assert_same( 1, (int) ( $GLOBALS['wp_test_http_calls'][0]['http_api_curl_hooks'] ?? 0 ) - $hooks_before_kw, 'V390.28: http_api_curl pinning hook active during keyword suggest HTTP call' );
	test_assert_same( $hooks_before_kw, $hooks_after_kw, 'V390.29: http_api_curl pinning hook cleaned up after keyword suggest HTTP call' );
}
