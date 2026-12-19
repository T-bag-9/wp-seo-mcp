<?php
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

$plugin_root = dirname( __DIR__ );

echo "=== 1. Running PHP Syntax Lint (php -l) ===\n";

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS )
);

$lint_total  = 0;
$lint_failed = 0;

foreach ( $iterator as $file ) {
	if ( ! $file instanceof SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
		continue;
	}

	$path = $file->getPathname();
	$lint_total++;
	$cmd    = escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $path ) . ' 2>&1';
	$output = [];
	$code   = 0;
	exec( $cmd, $output, $code );

	if ( 0 !== $code ) {
		$lint_failed++;
		fwrite( STDERR, "  [LINT FAIL] {$path}: " . implode( ' ', $output ) . "\n" );
	}
}

printf( "Linted %d PHP files (%d failed).\n\n", $lint_total, $lint_failed );

echo "=== 2. Running Test Suites ===\n";
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/test-security-auth.php';
require_once __DIR__ . '/test-transactions-rollback.php';
require_once __DIR__ . '/test-v130-regression.php';
require_once __DIR__ . '/test-adapters-parity.php';
require_once __DIR__ . '/test-elementor-v2.php';
require_once __DIR__ . '/test-gutenberg.php';
require_once __DIR__ . '/test-seopress-aioseo.php';
require_once __DIR__ . '/test-site-health-mcp-v2.php';
require_once __DIR__ . '/test-content-indexer.php';
require_once __DIR__ . '/test-internal-link-engine.php';
require_once __DIR__ . '/test-bulk-operations.php';
require_once __DIR__ . '/test-gsc-store.php';
require_once __DIR__ . '/test-content-decay.php';
require_once __DIR__ . '/test-reports-woocommerce.php';
require_once __DIR__ . '/test-boot-contract.php';
require_once __DIR__ . '/test-mutation-bus.php';
require_once __DIR__ . '/test-agent-dx.php';
require_once __DIR__ . '/test-wave53-scale-and-ui.php';
require_once __DIR__ . '/test-p0-hotfixes.php';
require_once __DIR__ . '/test-p1-fixes.php';
require_once __DIR__ . '/test-p2-scale-and-polish.php';
require_once __DIR__ . '/test-gemini-oauth-mcp.php';
require_once __DIR__ . '/test-woocommerce-manager-v182.php';
require_once __DIR__ . '/test-wave6a-security-and-locks.php';
require_once __DIR__ . '/test-wave6b-dx-profiles-stale.php';
require_once __DIR__ . '/test-wave7-guards-preflight.php';
require_once __DIR__ . '/test-wave8a-aeo-telemetry-citation.php';
require_once __DIR__ . '/test-wave8b-indexnow-watchdog-redirects.php';
require_once __DIR__ . '/test-wave9-agency-mcp-atomic.php';
require_once __DIR__ . '/test-wave10a-citation-cwv-schema.php';
require_once __DIR__ . '/test-wave10b-verification-regression.php';
require_once __DIR__ . '/test-wave10c-crawler-governance.php';
require_once __DIR__ . '/test-wave11a-site-architecture-graph.php';
require_once __DIR__ . '/test-wave11b-entity-integrity.php';
require_once __DIR__ . '/test-wave12a-url-inspection.php';
require_once __DIR__ . '/test-wave12b-ai-search-anomalies.php';
require_once __DIR__ . '/test-wave13a-mcp-playbooks.php';
require_once __DIR__ . '/test-wave13b-multilingual-merchant.php';
require_once __DIR__ . '/test-wave14a-agency-federation.php';
require_once __DIR__ . '/test-wave14b-v300-release.php';
require_once __DIR__ . '/test-wave15a-admin-ux-foundation.php';
require_once __DIR__ . '/test-wave15b-wizard-and-controls-ui.php';
require_once __DIR__ . '/test-wave15c-protocol-abilities-v310.php';
require_once __DIR__ . '/test-wave16a-incident-triage.php';
require_once __DIR__ . '/test-wave16b-impact-baseline-v320.php';
require_once __DIR__ . '/test-wave17a-woo-revenue-intelligence.php';
require_once __DIR__ . '/test-wave17b-mainwp-bridge-v330.php';
require_once __DIR__ . '/test-batch1-oauth-hardening.php';
require_once __DIR__ . '/test-mission2-mutation-reliability.php';
require_once __DIR__ . '/test-mission3-bridges-and-portal.php';
require_once __DIR__ . '/test-mission4-php83-release-v331.php';
require_once __DIR__ . '/test-mission5-mcp-session-hybrid.php';
require_once __DIR__ . '/test-mission6-webhook-outbox-ssrf.php';
require_once __DIR__ . '/test-mission7-retention-cron-telemetry.php';
require_once __DIR__ . '/test-mission8-yoast-sync-and-redirects.php';
require_once __DIR__ . '/test-mission9-shared-hosting-budgets.php';
require_once __DIR__ . '/test-mission10-multisite-policy.php';
require_once __DIR__ . '/test-v360-wave1-wave2.php';
require_once __DIR__ . '/test-v360-wave3-batch-widgets.php';
require_once __DIR__ . '/test-v360-wave4-classic-html.php';
require_once __DIR__ . '/test-v370-wave1-elementor-repeaters-and-post-core.php';
require_once __DIR__ . '/test-v370-wave2-gutenberg-media-schema.php';
require_once __DIR__ . '/test-v370-wave3-surfaces-menus-custom-meta.php';
require_once __DIR__ . '/test-v380-keywords-and-bundle-compiler.php';
require_once __DIR__ . '/test-v390-keyword-discovery.php';
require_once __DIR__ . '/test-v3100-content-intelligence.php';
require_once __DIR__ . '/test-v400-competitor-intelligence.php';
require_once __DIR__ . '/test-v410-byok-and-policy-engine.php';
require_once __DIR__ . '/test-v420-keyword-wave-a.php';
require_once __DIR__ . '/test-v420-keyword-wave-b.php';
require_once __DIR__ . '/test-v420-keyword-wave-c.php';
require_once __DIR__ . '/test-v420-keyword-wave-d.php';
require_once __DIR__ . '/test-v430-wave1-crawl-hygiene.php';
require_once __DIR__ . '/test-v430-wave2-blast-radius-recovery.php';
require_once __DIR__ . '/test-v500-wave1-commerce-intelligence.php';
require_once __DIR__ . '/test-v500-wave2-regression-guard.php';
require_once __DIR__ . '/test-v510-wave1a-debt-and-snapshots.php';
require_once __DIR__ . '/test-v510-wave1b-perf-diagnostics.php';
require_once __DIR__ . '/test-v520-wave2a-scale-and-content-intel.php';
require_once __DIR__ . '/test-v520-wave2b-commerce-and-search.php';
require_once __DIR__ . '/test-v530-wave3a-perf-mutations-and-jobs.php';
require_once __DIR__ . '/test-v530-wave3b-lcp-assets-and-media.php';
require_once __DIR__ . '/test-v540-wave4a-builder-perf.php';
require_once __DIR__ . '/test-v540-wave4b-watchdog-crux-cf.php';
require_once __DIR__ . '/test-v550-stabilization-and-admin-sync.php';
require_once __DIR__ . '/test-license-manager.php';

$suites = [
	'Security & Auth'       => 'run_security_auth_tests',
	'Transactions/Rollback' => 'run_transactions_rollback_tests',
	'v1.3.0 Regression'     => 'run_v130_regression_tests',
	'Adapters Parity'       => 'run_adapters_parity_tests',
	'Elementor V2'          => 'run_elementor_v2_tests',
	'Gutenberg Blocks'      => 'run_gutenberg_tests',
	'SEOPress & AIOSEO'     => 'run_seopress_aioseo_tests',
	'Site Health & MCP V2'  => 'run_site_health_mcp_v2_tests',
	'Content Indexer'       => 'run_content_indexer_tests',
	'Internal Link Engine'  => 'run_internal_link_engine_tests',
	'Bulk Operations'       => 'run_bulk_operations_tests',
	'GSC Store & Sync'      => 'run_gsc_store_tests',
	'Content Decay'         => 'run_content_decay_tests',
	'Reports & WooCommerce' => 'run_reports_woocommerce_tests',
	'Boot Contract'         => 'run_boot_contract_tests',
	'Mutation Bus (v1.8.0)' => 'run_mutation_bus_tests',
	'Agent-DX (v1.8.0)'     => 'run_agent_dx_tests',
	'Wave 5.3 Scale & UI'   => 'run_wave53_scale_and_ui_tests',
	'P0 Hotfixes'             => 'run_p0_hotfixes_tests',
	'P1 Stability & Rollback' => 'run_p1_fixes_tests',
	'P2 Scale & Polish'       => 'run_p2_scale_and_polish_tests',
	'Gemini OAuth & MCP'      => 'run_gemini_oauth_mcp_tests',
	'WooCommerce v1.8.2'      => 'run_woocommerce_manager_v182_tests',
	'Wave 6A Security/Locks'  => 'run_wave6a_security_and_locks_tests',
	'Wave 6B DX/Profiles'     => 'run_wave6b_dx_profiles_stale_tests',
	'Wave 7 Guards/Preflight' => 'run_wave7_guards_preflight_tests',
	'Wave 8A AEO/Telemetry'   => 'run_wave8a_aeo_telemetry_citation_tests',
	'Wave 8B IndexNow/Watchdog' => 'run_wave8b_indexnow_watchdog_redirects_tests',
	'Wave 9 Agency/MCP/Atomic'  => 'run_wave9_agency_mcp_atomic_tests',
	'Wave 10A Citation/CWV/Sch' => 'run_wave10a_citation_cwv_schema_tests',
	'Wave 10B Verify/Drift/Reg' => 'run_wave10b_verification_regression_tests',
	'Wave 10C Crawler Govern.'  => 'run_wave10c_crawler_governance_tests',
	'Wave 11A Site Arch. Graph' => 'run_wave11a_site_architecture_graph_tests',
	'Wave 11B Entity/Fresh/Lnk' => 'run_wave11b_entity_integrity_tests',
	'Wave 12A URL Inspection'   => 'run_wave12a_url_inspection_tests',
	'Wave 12B AI Search/Anom.'  => 'run_wave12b_ai_search_anomalies_tests',
	'Wave 13A MCP Playbooks'    => 'run_wave13a_mcp_playbooks_tests',
	'Wave 13B Multiling/Merch.' => 'run_wave13b_multilingual_merchant_tests',
	'Wave 14A Agency Federat.'  => 'run_wave14a_agency_federation_tests',
	'Wave 14B v3.0.0 Release'   => 'run_wave14b_v300_release_tests',
	'Wave 15A Admin UX Found.'  => 'run_wave15a_admin_ux_foundation_tests',
	'Wave 15B Wizard & Controls'=> 'run_wave15b_wizard_and_controls_ui_tests',
	'Wave 15C Proto/Abil/v3.1'  => 'run_wave15c_protocol_abilities_v310_tests',
	'Wave 16A Incident Triage'  => 'run_wave16a_incident_triage_tests',
	'Wave 16B Impact/Base v3.2' => 'run_wave16b_impact_baseline_v320_tests',
	'Wave 17A Woo Revenue/GSC'  => 'run_wave17a_woo_revenue_intelligence_tests',
	'Wave 17B MainWP Bridge v3.3'=> 'run_wave17b_mainwp_bridge_v330_tests',
	'Batch 1 OAuth Hardening'   => 'run_batch1_oauth_hardening_tests',
	'Mission 2 Mutation Bus'    => 'run_mission2_mutation_reliability_tests',
	'Mission 3 Bridges & Portal'=> 'run_mission3_bridges_and_portal_tests',
	'Mission 4 PHP 8.3 & v3.3.1'=> 'run_mission4_php83_release_v331_tests',
	'Mission 5 MCP Session'     => 'run_mission5_mcp_session_hybrid_tests',
	'Mission 6 Webhook & SSRF'  => 'run_mission6_webhook_outbox_ssrf_tests',
	'Mission 7 Retention & SQL' => 'run_mission7_retention_cron_telemetry_tests',
	'Mission 8 Yoast Sync/Redir'=> 'run_mission8_yoast_sync_and_redirects_tests',
	'Mission 9 Shared Budgets'  => 'run_mission9_shared_hosting_budgets_tests',
	'Mission 10 Multisite'      => 'run_mission10_multisite_policy_tests',
	'v3.6.0 Wave 1 & 2'         => 'run_v360_wave1_wave2_tests',
	'v3.6.0 Wave 3 Batch'       => 'run_v360_wave3_batch_widgets_tests',
	'v3.6.0 Wave 4 ClassicHTML' => 'run_v360_wave4_classic_html_tests',
	'v3.7.0 Wave 1 Exp.'        => 'run_v370_wave1_elementor_repeaters_and_post_core_tests',
	'v3.7.0 Wave 2 Exp.'        => 'run_v370_wave2_gutenberg_media_schema_tests',
	'v3.7.0 Wave 3 Surfaces'    => 'run_v370_wave3_surfaces_menus_custom_meta_tests',
	'v3.8.0 Keywords & Bundle'  => 'run_v380_keywords_and_bundle_compiler_tests',
	'v3.9.0 Keyword Discovery'  => 'run_v390_keyword_discovery_tests',
	'v3.10.0 Content Intel.'    => 'run_v3100_content_intelligence_tests',
	'v4.0.0 Competitor Intel.'  => 'run_v400_competitor_intelligence_tests',
	'v4.1.0 BYOK & Policy'      => 'run_v410_byok_and_policy_engine_tests',
	'v4.2.0 Keyword Wave A'     => 'run_v420_keyword_wave_a_tests',
	'v4.2.0 Keyword Wave B'     => 'run_v420_keyword_wave_b_tests',
	'v4.2.0 Keyword Wave C'     => 'run_v420_keyword_wave_c_tests',
	'v4.2.0 Keyword Wave D'     => 'run_v420_keyword_wave_d_tests',
	'v4.3.0 Wave 1 Crawl'       => 'run_v430_wave1_crawl_hygiene_tests',
	'v4.3.0 Wave 2 Recovery'    => 'run_v430_wave2_blast_radius_recovery_tests',
	'v5.0.0 Wave 1 Commerce'    => 'run_v500_wave1_commerce_intelligence_tests',
	'v5.0.0 Wave 2 Regression'  => 'run_v500_wave2_regression_guard_tests',
	'v5.1.0 Wave 1A Debt/Snap'  => 'run_v510_wave1a_debt_and_snapshots_tests',
	'v5.1.0 Wave 1B Perf/Cache' => 'run_v510_wave1b_perf_diagnostics_tests',
	'v5.2.0 Wave 2A Scale/Intel' => 'run_v520_wave2a_scale_and_content_intel_tests',
	'v5.2.0 Wave 2B Woo/Search'  => 'run_v520_wave2b_commerce_and_search_tests',
	'v5.3.0 Wave 3A Perf/Jobs'   => 'run_v530_wave3a_perf_mutations_and_jobs_tests',
	'v5.3.0 Wave 3B LCP/Media'   => 'run_v530_wave3b_lcp_assets_and_media_tests',
	'v5.4.0 Wave 4A Builder'     => 'run_v540_wave4a_builder_perf_tests',
	'v5.4.0 Wave 4B Watchdog/CF' => 'run_v540_wave4b_watchdog_crux_cf_tests',
	'v5.5.0 Stabiliz./Admin'     => 'run_v550_stabilization_and_admin_sync_tests',
	'License Manager'           => 'run_license_manager_tests',
];

foreach ( $suites as $label => $fn ) {
	$before_pass = $GLOBALS['wp_test_stats']['passed'];
	$before_fail = $GLOBALS['wp_test_stats']['failed'];
	$fn();
	$delta_pass = $GLOBALS['wp_test_stats']['passed'] - $before_pass;
	$delta_fail = $GLOBALS['wp_test_stats']['failed'] - $before_fail;
	printf( "  %-24s -> PASS: %d | FAIL: %d\n", $label, $delta_pass, $delta_fail );
}

$total_pass = $GLOBALS['wp_test_stats']['passed'];
$total_fail = $GLOBALS['wp_test_stats']['failed'];

echo "\n=== Summary ===\n";
printf( "Total Assertions: %d PASS, %d FAIL | Lint Errors: %d\n", $total_pass, $total_fail, $lint_failed );

if ( $lint_failed > 0 || $total_fail > 0 ) {
	exit( 1 );
}

echo "ALL CHECKS PASSED!\n";
exit( 0 );
