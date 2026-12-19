# WP SEO MCP - Directory Tree

> Auto-generated on 2026-12-19 14:37:28 UTC. Do not edit manually.

```text
wp-seo-mcp/
+-- admin/
|   +-- views/
|   |   +-- partials/
|   |   |   +-- header.php
|   |   |   +-- tab-activity.php
|   |   |   +-- tab-connect.php
|   |   |   +-- tab-keywords.php
|   |   |   +-- tab-overview.php
|   |   |   +-- tab-reports.php
|   |   |   +-- tab-settings.php
|   |   |   \-- wizard.php
|   |   \-- settings-view.php
|   \-- class-settings-page.php
+-- docs/
|   \-- AGENCY-HUB-ARCHITECTURE.md
+-- includes/
|   +-- adapters/
|   |   +-- class-aioseo-adapter.php
|   |   +-- class-native-adapter.php
|   |   +-- class-null-redirect-adapter.php
|   |   +-- class-rankmath-adapter.php
|   |   +-- class-rankmath-redirect-adapter.php
|   |   +-- class-redirection-plugin-adapter.php
|   |   +-- class-seopress-adapter.php
|   |   +-- class-yoast-adapter.php
|   |   +-- class-yoast-redirect-adapter.php
|   |   +-- interface-redirect-adapter.php
|   |   \-- interface-seo-adapter.php
|   +-- admin/
|   |   \-- class-admin-preview-renderer.php
|   +-- helpers/
|   |   +-- class-content-quality-analyzer.php
|   |   +-- class-elementor-dom-helper.php
|   |   +-- class-keyword-intelligence-scorer.php
|   |   +-- class-main-content-extractor.php
|   |   \-- class-path-normalizer.php
|   +-- integrations/
|   |   +-- class-ai-bot-telemetry.php
|   |   +-- class-ai-crawler-governance.php
|   |   +-- class-bulk-job-runner.php
|   |   +-- class-byok-provider-manager.php
|   |   +-- class-classic-html-service.php
|   |   +-- class-client-approval-portal.php
|   |   +-- class-competitor-intelligence-engine.php
|   |   +-- class-content-decay-engine.php
|   |   +-- class-content-disposition-engine.php
|   |   +-- class-content-indexer.php
|   |   +-- class-content-similarity-engine.php
|   |   +-- class-dataforseo-provider.php
|   |   +-- class-elementor-v2-service.php
|   |   +-- class-entity-integrity-engine.php
|   |   +-- class-gsc-client.php
|   |   +-- class-gsc-store.php
|   |   +-- class-gutenberg-service.php
|   |   +-- class-incident-triage-engine.php
|   |   +-- class-indexnow-client.php
|   |   +-- class-internal-link-engine.php
|   |   +-- class-keyword-intelligence-engine.php
|   |   +-- class-llms-runtime.php
|   |   +-- class-optimization-bundle-compiler.php
|   |   +-- class-preflight-analyzer.php
|   |   +-- class-regression-guard-service.php
|   |   +-- class-report-generator.php
|   |   +-- class-safe-http-probe.php
|   |   +-- class-schema-runtime.php
|   |   +-- class-serper-provider.php
|   |   +-- class-snapshot-store.php
|   |   +-- class-webhook-dispatcher.php
|   |   +-- class-woocommerce-revenue-engine.php
|   |   +-- class-zero-result-search-telemetry.php
|   |   \-- interface-seo-data-provider.php
|   +-- mcp/
|   |   +-- class-abilities-bridge.php
|   |   +-- class-finding-formatter.php
|   |   +-- class-jsonrpc-handler.php
|   |   +-- class-mcp-resources.php
|   |   +-- class-rest-controller.php
|   |   \-- class-tool-registry.php
|   +-- mutations/
|   |   +-- class-classic-html-mutation-handler.php
|   |   +-- class-controls-mutation-handler.php
|   |   +-- class-custom-text-mutation-handler.php
|   |   +-- class-elementor-mutation-handler.php
|   |   +-- class-gutenberg-mutation-handler.php
|   |   +-- class-link-redirect-mutation-handler.php
|   |   +-- class-media-mutation-handler.php
|   |   +-- class-meta-mutation-handler.php
|   |   +-- class-mutation-bus.php
|   |   +-- class-performance-mutation-handler.php
|   |   +-- class-post-core-mutation-handler.php
|   |   +-- class-schema-site-mutation-handler.php
|   |   +-- class-woocommerce-mutation-handler.php
|   |   \-- interface-mutation-handler.php
|   +-- performance/
|   |   +-- class-cloudflare-byok-client.php
|   |   +-- class-perf-builder-auditor.php
|   |   +-- class-perf-cache-bridge.php
|   |   +-- class-perf-lcp-media-engine.php
|   |   +-- class-perf-runtime-tweaks.php
|   |   +-- class-perf-server-auditor.php
|   |   \-- class-perf-watchdog-correlator.php
|   +-- security/
|   |   +-- class-atomic-lock.php
|   |   +-- class-audit-logger.php
|   |   +-- class-auth.php
|   |   +-- class-guard.php
|   |   +-- class-license-manager.php
|   |   +-- class-oauth-server.php
|   |   +-- class-policy-engine.php
|   |   \-- class-secret-vault.php
|   \-- tools/
|       +-- class-tool-assets-lcp.php
|       +-- class-tool-audit-posts.php
|       +-- class-tool-bulk-operations.php
|       +-- class-tool-classic-html.php
|       +-- class-tool-competitor-intelligence.php
|       +-- class-tool-cwv.php
|       +-- class-tool-diagnose-page.php
|       +-- class-tool-editable-surfaces.php
|       +-- class-tool-elementor-audit.php
|       +-- class-tool-elementor-text.php
|       +-- class-tool-gsc-opportunities.php
|       +-- class-tool-gsc.php
|       +-- class-tool-gutenberg-blocks.php
|       +-- class-tool-indexability.php
|       +-- class-tool-internal-links-manager.php
|       +-- class-tool-keyword-research.php
|       +-- class-tool-links.php
|       +-- class-tool-media-alt.php
|       +-- class-tool-optimization-bundle.php
|       +-- class-tool-performance-health.php
|       +-- class-tool-performance-manager.php
|       +-- class-tool-post-core-text.php
|       +-- class-tool-redirects.php
|       +-- class-tool-rendered-content.php
|       +-- class-tool-reports.php
|       +-- class-tool-schema-graph.php
|       +-- class-tool-schema.php
|       +-- class-tool-seo-controls.php
|       +-- class-tool-site-health.php
|       +-- class-tool-site-meta-text.php
|       +-- class-tool-taxonomies.php
|       +-- class-tool-update-meta.php
|       +-- class-tool-woocommerce-manager.php
|       \-- class-tool-woocommerce-seo.php
+-- uninstall.php
\-- wp-seo-mcp.php
```
