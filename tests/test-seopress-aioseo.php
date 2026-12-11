<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_SEO_MCP\Adapters\AIOSEO_Adapter;
use WP_SEO_MCP\Adapters\Native_Adapter;
use WP_SEO_MCP\Adapters\SEOPress_Adapter;
use WP_SEO_MCP\Integrations\Schema_Runtime;
use WP_SEO_MCP\Security\Auth;
use WP_SEO_MCP\Security\Guard;
use WP_SEO_MCP\Tools\Tool_Indexability;

function run_seopress_aioseo_tests(): void {
	wp_seo_mcp_test_reset();

	$GLOBALS['wp_test_users'][1] = (object) [
		'ID'   => 1,
		'caps' => [ 'edit_post' => true, 'manage_options' => true, 'edit_others_posts' => true, 'manage_categories' => true ],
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

	// =========================================================================
	// 1. SEOPress_Adapter Parity
	// =========================================================================
	$seopress = new SEOPress_Adapter();
	test_assert_same( 'seopress', $seopress->get_provider_name(), 'SEOPress provider name is seopress' );
	$sp_caps = $seopress->get_capabilities();
	test_assert_same( false, $sp_caps['sitemap_exclusions'] ?? true, 'SEOPress sitemap_exclusions capability is false' );

	$GLOBALS['wp_test_posts'][200] = new WP_Post(
		[
			'ID'          => 200,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_name'   => 'seopress-post',
			'post_title'  => 'SEOPress Post',
		]
	);

	$seopress->update_field( 200, 'title', 'SP Title' );
	$seopress->update_field( 200, 'description', 'SP Desc' );
	$seopress->update_field( 200, 'focus_keyword', 'seopress keyword' );
	$seopress->update_field( 200, 'canonical', 'https://example.com/sp-canonical/' );

	test_assert_same( 'SP Title', get_post_meta( 200, '_seopress_titles_title', true ), 'SEOPress writes _seopress_titles_title' );
	test_assert_same( 'SP Desc', get_post_meta( 200, '_seopress_titles_desc', true ), 'SEOPress writes _seopress_titles_desc' );
	test_assert_same( 'seopress keyword', get_post_meta( 200, '_seopress_analysis_target_kw', true ), 'SEOPress writes _seopress_analysis_target_kw' );
	test_assert_same( 'https://example.com/sp-canonical/', get_post_meta( 200, '_seopress_robots_canonical', true ), 'SEOPress writes _seopress_robots_canonical' );

	$sp_meta = $seopress->get_meta( 200 );
	test_assert_same( 'SP Title', $sp_meta['title'], 'SEOPress get_meta reads title' );
	test_assert_same( 'seopress keyword', $sp_meta['focus_keyword'], 'SEOPress get_meta reads focus_keyword' );

	$seopress->update_field( 200, 'canonical', '' );
	test_assert_same( '', $seopress->get_field( 200, 'canonical' ), 'SEOPress clears canonical when empty' );

	// SEOPress Robots (yes / delete).
	$seopress->update_robots( 200, [ 'noindex', 'nofollow' ] );
	test_assert_same( 'yes', get_post_meta( 200, '_seopress_robots_index', true ), 'SEOPress writes yes for noindex' );
	test_assert_same( 'yes', get_post_meta( 200, '_seopress_robots_follow', true ), 'SEOPress writes yes for nofollow' );
	test_assert_same( [ 'noindex', 'nofollow' ], $seopress->get_robots( 200 ), 'SEOPress get_robots returns active directives' );

	// Tool_Indexability must NOT emit noindex_not_excluded_from_sitemap on SEOPress.
	$auth = new Auth();
	$auth->set_client_context( 'tok_sp', [ 'read_only' ] );
	$guard    = new Guard( $auth );
	$idx_tool = new Tool_Indexability( $guard, $seopress );
	$idx_res   = $idx_tool->handle( [ 'post_type' => 'post' ] );
	$idx_codes = array_column( $idx_res['findings'] ?? [], 'code' );
	test_assert_true( ! in_array( 'noindex_not_excluded_from_sitemap', $idx_codes, true ), 'Tool_Indexability skips noindex_not_excluded_from_sitemap on SEOPress' );

	$seopress->update_robots( 200, [] );
	test_assert_same( [], $seopress->get_robots( 200 ), 'SEOPress clears robots directives' );

	// SEOPress Social.
	$seopress->update_social(
		200,
		[
			'og_title'            => 'SP OG Title',
			'og_description'      => 'SP OG Desc',
			'og_image'            => 'https://example.com/sp-og.jpg',
			'twitter_title'       => 'SP TW Title',
			'twitter_description' => 'SP TW Desc',
		]
	);
	$sp_social = $seopress->get_social( 200 );
	test_assert_same( 'SP OG Title', $sp_social['og_title'], 'SEOPress social round-trips og_title' );
	test_assert_same( 'SP TW Desc', $sp_social['twitter_description'], 'SEOPress social round-trips twitter_description' );

	// SEOPress Taxonomy.
	$GLOBALS['wp_test_terms'][20] = new WP_Term( [ 'term_id' => 20, 'taxonomy' => 'category', 'name' => 'News', 'slug' => 'news', 'description' => 'Old' ] );
	$seopress->update_term_seo(
		20,
		'category',
		[
			'term_description' => 'Updated News',
			'seo_title'        => 'News SEO',
			'seo_description'  => 'News Meta Desc',
			'robots'           => [ 'noindex' ],
		]
	);
	$sp_term = $seopress->get_term_seo( 20, 'category' );
	test_assert_same( 'Updated News', $sp_term['term_description'] ?? '', 'SEOPress updates term description' );
	test_assert_same( 'News SEO', $sp_term['seo_title'] ?? '', 'SEOPress updates term seo_title' );
	test_assert_same( [ 'noindex' ], $sp_term['robots'] ?? [], 'SEOPress updates term robots' );

	// SEOPress Schema (_seopress_pro_schemas_manual with dynamic: true).
	update_post_meta(
		200,
		'_seopress_pro_schemas_manual',
		[
			[ '_seopress_pro_rich_snippets_type' => 'article' ],
		]
	);
	$sp_schemas = $seopress->get_post_schemas( 200 );
	test_assert_same( 'Article', $sp_schemas['_seopress_pro_schemas_manual:0']['@type'] ?? '', 'SEOPress extracts _seopress_pro_schemas_manual type' );
	test_assert_true( ! empty( $sp_schemas['_seopress_pro_schemas_manual:0']['metadata']['dynamic'] ), 'SEOPress schema marks dynamic=true' );

	// SEOPress registers no frontend hooks.
	$before_wp_head = count( $GLOBALS['wp_test_actions']['wp_head'] ?? [] );
	$seopress->register_frontend_hooks();
	test_assert_same( $before_wp_head, count( $GLOBALS['wp_test_actions']['wp_head'] ?? [] ), 'SEOPress_Adapter registers no wp_head hooks' );

	// =========================================================================
	// 2. AIOSEO_Adapter Parity
	// =========================================================================
	$aioseo = new AIOSEO_Adapter();
	test_assert_same( 'aioseo', $aioseo->get_provider_name(), 'AIOSEO provider name is aioseo' );
	$aio_caps = $aioseo->get_capabilities();
	test_assert_true( ! empty( $aio_caps['sitemap_exclusions'] ), 'AIOSEO sitemap_exclusions capability is true' );

	$GLOBALS['wp_test_posts'][201] = new WP_Post(
		[
			'ID'          => 201,
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_name'   => 'aioseo-post',
			'post_title'  => 'AIOSEO Post',
		]
	);

	// Seed existing keyphrases JSON with additional keyphrases to verify preservation.
	$GLOBALS['wpdb']->insert(
		'wp_aioseo_posts',
		[
			'post_id'     => 201,
			'keyphrases'  => wp_json_encode(
				[
					'focus'      => [ 'keyphrase' => 'old kw' ],
					'additional' => [ [ 'keyphrase' => 'secondary kw' ] ],
				]
			),
			'schema_type' => 'Article',
		]
	);

	$aioseo->update_field( 201, 'title', 'AIO Title' );
	$aioseo->update_field( 201, 'description', 'AIO Desc' );
	$aioseo->update_field( 201, 'focus_keyword', 'new primary kw' );
	$aioseo->update_field( 201, 'canonical', 'https://example.com/aio-canonical/' );

	// Check postmeta mirror + wp_aioseo_posts row.
	test_assert_same( 'AIO Title', get_post_meta( 201, '_aioseo_title', true ), 'AIOSEO mirrors _aioseo_title to postmeta' );
	test_assert_same( 'AIO Desc', get_post_meta( 201, '_aioseo_description', true ), 'AIOSEO mirrors _aioseo_description to postmeta' );
	$aio_meta = $aioseo->get_meta( 201 );
	test_assert_same( 'AIO Title', $aio_meta['title'], 'AIOSEO reads title from wp_aioseo_posts' );
	test_assert_same( 'new primary kw', $aio_meta['focus_keyword'], 'AIOSEO reads updated focus_keyword' );
	test_assert_same( 'https://example.com/aio-canonical/', $aio_meta['canonical'], 'AIOSEO reads canonical_url' );

	$aio_row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_aioseo_posts WHERE post_id = 201 LIMIT 1', 'ARRAY_A' );
	$kp_json = json_decode( (string) ( $aio_row['keyphrases'] ?? '' ), true );
	test_assert_same( 'secondary kw', $kp_json['additional'][0]['keyphrase'] ?? '', 'AIOSEO preserves additional keyphrases when updating focus_keyword' );

	// AIOSEO Robots (robots_default = 0/1).
	$aioseo->update_robots( 201, [ 'noindex', 'noarchive' ] );
	$aio_row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_aioseo_posts WHERE post_id = 201 LIMIT 1', 'ARRAY_A' );
	test_assert_same( 0, (int) ( $aio_row['robots_default'] ?? -1 ), 'AIOSEO sets robots_default=0 when directives active' );
	test_assert_same( 1, (int) ( $aio_row['robots_noindex'] ?? 0 ), 'AIOSEO sets robots_noindex=1' );
	test_assert_same( [ 'noindex', 'noarchive' ], $aioseo->get_robots( 201 ), 'AIOSEO get_robots returns active directives' );

	$aioseo->update_robots( 201, [] );
	$aio_row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_aioseo_posts WHERE post_id = 201 LIMIT 1', 'ARRAY_A' );
	test_assert_same( 1, (int) ( $aio_row['robots_default'] ?? -1 ), 'AIOSEO sets robots_default=1 when directives cleared' );
	test_assert_same( [], $aioseo->get_robots( 201 ), 'AIOSEO get_robots returns empty when robots_default=1' );

	// AIOSEO Social.
	$aioseo->update_social(
		201,
		[
			'og_title'             => 'AIO OG Title',
			'og_description'       => 'AIO OG Desc',
			'og_image'             => 'https://example.com/aio.jpg',
			'twitter_title'        => 'AIO TW Title',
			'twitter_description'  => 'AIO TW Desc',
			'twitter_use_facebook' => 'on',
		]
	);
	$aio_social = $aioseo->get_social( 201 );
	test_assert_same( 'AIO OG Title', $aio_social['og_title'], 'AIOSEO social reads og_title' );
	test_assert_same( 'https://example.com/aio.jpg', $aio_social['og_image'], 'AIOSEO social reads og_image' );
	test_assert_same( 'on', $aio_social['twitter_use_facebook'], 'AIOSEO social reads twitter_use_og as on' );
	test_assert_same( 'AIO TW Title', get_post_meta( 201, '_aioseo_twitter_title', true ), 'AIOSEO mirrors _aioseo_twitter_title to postmeta' );

	// AIOSEO Taxonomy (wp_aioseo_terms).
	$GLOBALS['wp_test_terms'][21] = new WP_Term( [ 'term_id' => 21, 'taxonomy' => 'category', 'name' => 'Tech', 'slug' => 'tech', 'description' => 'Tech desc' ] );
	$aioseo->update_term_seo(
		21,
		'category',
		[
			'seo_title'       => 'Tech SEO Title',
			'seo_description' => 'Tech SEO Desc',
			'robots'          => [ 'noindex' ],
		]
	);
	$aio_term = $aioseo->get_term_seo( 21, 'category' );
	test_assert_same( 'Tech SEO Title', $aio_term['seo_title'] ?? '', 'AIOSEO reads term title from wp_aioseo_terms' );
	test_assert_same( [ 'noindex' ], $aio_term['robots'] ?? [], 'AIOSEO reads term robots from wp_aioseo_terms' );

	// AIOSEO Taxonomy fallback to termmeta when wp_aioseo_terms table is absent.
	unset( $GLOBALS['wpdb']->tables['wp_aioseo_terms'] );
	$aioseo_fallback = new AIOSEO_Adapter();
	$GLOBALS['wp_test_terms'][22] = new WP_Term( [ 'term_id' => 22, 'taxonomy' => 'category', 'name' => 'Fallback', 'slug' => 'fallback', 'description' => 'FB' ] );
	$aioseo_fallback->update_term_seo(
		22,
		'category',
		[
			'seo_title'       => 'FB Title',
			'seo_description' => 'FB Desc',
			'robots'          => [ 'nofollow' ],
		]
	);
	$aio_term_fb = $aioseo_fallback->get_term_seo( 22, 'category' );
	test_assert_same( 'FB Title', $aio_term_fb['seo_title'] ?? '', 'AIOSEO term fallback writes/reads termmeta when wp_aioseo_terms absent' );
	test_assert_same( [ 'nofollow' ], $aio_term_fb['robots'] ?? [], 'AIOSEO term fallback reads _aioseo_robots termmeta' );

	// AIOSEO Sitemap exclusions & Schema.
	update_option(
		'aioseo_options',
		wp_json_encode(
			[
				'sitemap' => [
					'general' => [
						'advancedSettings' => [
							'excludePosts' => [
								[ 'value' => 201 ],
								305,
							],
						],
					],
				],
			]
		)
	);
	test_assert_same( [ 201, 305 ], $aioseo->get_sitemap_excluded_post_ids(), 'AIOSEO parses aioseo_options excludePosts' );

	$aio_schemas = $aioseo->get_post_schemas( 201 );
	test_assert_same( 'Article', $aio_schemas['aioseo:schema_type']['@type'] ?? '', 'AIOSEO reads schema_type from wp_aioseo_posts' );
	test_assert_true( ! empty( $aio_schemas['aioseo:schema_type']['metadata']['dynamic'] ), 'AIOSEO schema marks dynamic=true' );

	$before_wp_head = count( $GLOBALS['wp_test_actions']['wp_head'] ?? [] );
	$aioseo->register_frontend_hooks();
	test_assert_same( $before_wp_head, count( $GLOBALS['wp_test_actions']['wp_head'] ?? [] ), 'AIOSEO_Adapter registers no wp_head hooks' );

	// =========================================================================
	// 3. Schema_Runtime for SEOPress & AIOSEO
	// =========================================================================
	$rt_sp = new Schema_Runtime( 'seopress' );
	$rt_sp->register();
	test_assert_true( isset( $GLOBALS['wp_test_filters']['seopress_json_schema_generator_get_jsons'] ), 'Schema_Runtime registers seopress_json_schema_generator_get_jsons' );

	$rt_aio = new Schema_Runtime( 'aioseo' );
	$rt_aio->register();
	test_assert_true( isset( $GLOBALS['wp_test_filters']['aioseo_schema_output'] ), 'Schema_Runtime registers aioseo_schema_output' );

	$GLOBALS['wp_test_queried_post_id'] = 201;
	update_post_meta(
		201,
		Schema_Runtime::META_KEY,
		wp_json_encode(
			[
				'disabled_types' => [ 'Article', 'WebSite', 'Organization' ],
				'entities'       => [
					[
						'@type'      => 'FAQPage',
						'mainEntity' => [
							[
								'@type'          => 'Question',
								'name'           => 'Q1',
								'acceptedAnswer' => [ '@type' => 'Answer', 'text' => 'A1' ],
							],
						],
					],
				],
			]
		)
	);

	$sample_graph = [
		'website' => [ '@type' => 'WebSite', 'name' => 'Site' ],
		'org'     => [ '@type' => 'Organization', 'name' => 'Org' ],
		'article' => [ '@type' => 'Article', 'headline' => 'Post' ],
	];

	$sp_out = $rt_sp->filter_json_ld( $sample_graph );
	test_assert_true( ! isset( $sp_out['article'] ), 'SEOPress Schema_Runtime removes Article' );
	test_assert_true( isset( $sp_out['website'], $sp_out['org'] ), 'SEOPress Schema_Runtime protects WebSite and Organization' );
	test_assert_true( isset( $sp_out['wp_seo_mcp_0'] ) && 'FAQPage' === ( $sp_out['wp_seo_mcp_0']['@type'] ?? '' ), 'SEOPress Schema_Runtime injects FAQPage' );

	$aio_out = $rt_aio->filter_indexed_graph( array_values( $sample_graph ) );
	$aio_types = array_column( $aio_out, '@type' );
	test_assert_same( [ 0, 1, 2 ], array_keys( $aio_out ), 'AIOSEO Schema_Runtime returns sequential array_values()' );
	test_assert_true( ! in_array( 'Article', $aio_types, true ), 'AIOSEO Schema_Runtime removes Article' );
	test_assert_true( in_array( 'WebSite', $aio_types, true ) && in_array( 'Organization', $aio_types, true ), 'AIOSEO Schema_Runtime protects WebSite and Organization' );
	test_assert_true( in_array( 'FAQPage', $aio_types, true ), 'AIOSEO Schema_Runtime injects FAQPage' );

	// =========================================================================
	// 4. Native_Adapter::get_detected_seo_plugins()
	// =========================================================================
	if ( ! defined( 'SEOPRESS_VERSION' ) ) {
		define( 'SEOPRESS_VERSION', '8.0.0' );
	}
	if ( ! defined( 'AIOSEO_VERSION' ) ) {
		define( 'AIOSEO_VERSION', '4.7.0' );
	}
	$detected = Native_Adapter::get_detected_seo_plugins();
	test_assert_true( in_array( 'seopress', $detected, true ) && in_array( 'aioseo', $detected, true ), 'Native_Adapter::get_detected_seo_plugins() detects active SEO plugins' );
}
