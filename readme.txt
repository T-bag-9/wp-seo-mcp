=== WP SEO MCP ===
Contributors: customdeveloper
Tags: seo, mcp, ai, rank-math, yoast, elementor, gutenberg, woocommerce
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 5.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Standalone Model Context Protocol (MCP) server for AI-assisted WordPress SEO auditing, safe staged mutations, and technical SEO automation.

== Description ==

WP SEO MCP exposes a standalone, zero-dependency JSON-RPC 2.0 / Streamable HTTP Model Context Protocol (MCP) server directly from WordPress for compatible AI clients (Gemini, Claude, Cursor, and WordPress Abilities API consumers).

Key capabilities:
* OAuth 2.1 with PKCE (S256), Dynamic Client Registration (DCR), and scoped API tokens.
* Unified Mutation Bus with human-approval staging queue, atomic row locking, Read-After-Write verification, and conflict-safe rollback.
* SEO adapters for Rank Math, Yoast SEO, SEOPress, AIOSEO, and Native WordPress; redirect adapters for Rank Math, Redirection, and Yoast Premium.
* Safe Elementor (Classic & Atomic V4), Gutenberg block, WooCommerce, Google Search Console, and AEO governance tooling.

== Requirements ==

* WordPress 6.0 or higher
* PHP 8.1 or higher (tested against PHP 8.1, 8.2, 8.3, 8.4, and 8.5; forward-compatibility tested on PHP 8.6)
* HTTPS enabled for non-local MCP and OAuth 2.1 connections
* WordPress Multisite: Supported via per-site activation only (Network Activation is intentionally blocked to enforce per-site credential, OAuth, GSC, and database table isolation)

== Changelog ==

= 5.5.0 =
* Stabilization, Rollback Hardening, Full Admin UX & MCP Resources Sync: Fixed P0 Settings save overwrite (`enable_performance_module`, `enable_zero_result_search_telemetry`, `enable_scheduled_dual_watchdog` now preserved/saved via `array_merge`), fixed real-MySQL `ERROR 1064` in `bulk_db_cleanup` (`orphaned_postmeta` two-step `SELECT meta_id` + `DELETE ... WHERE meta_id IN`), added paired `_transient_<name>` deletion for `expired_transients` and meta-safe `post_revisions` cleanup, fixed `Perf_Watchdog_Correlator::detect_environment_drift()` fingerprint persistence + added opt-in daily `wp_seo_mcp_daily_watchdog` WP-Cron, added `Media_Mutation_Handler` for path-safe `media:resize` rollback, batched Cloudflare URL purges in `Perf_Cache_Bridge::flush_debounced_purges()`, wired v5.1–v5.5 Admin UI controls (Kill-Switch, Safe Mode banner, PSI/CrUX & Cloudflare BYOK, `performance` profile card, `seo_performance_executive` report card, overview snapshot card, structured diff tables), and synced `wp-seo://seo/config`, `wp-seo://site/health-snapshot`, and `performance_optimization_workflow` playbook/prompt. Tool count stays locked at 31 core / 35 total; DB stays at 2.4.0.

= 5.4.0 =
* Deep Builder Performance, Direct CrUX, Watchdog Correlator, Cloudflare BYOK & Dual Executive Reports (Waves 4A–4B): Added `Perf_Builder_Auditor` (`builder_perf_deep`, `elementor_css_bloat`, `woodmart_audit`, diagnostics-only `heavy_embeds`, and CWV-correlated `template_matrix` in `audit_elementor_page_weight`), direct `get_crux_field_data` in `audit_core_web_vitals` (origin fallback + `Snapshot_Store`), `Perf_Watchdog_Correlator` (`correlate_changes` timeline + `dual_watchdog` with `perf.regression_detected` webhook), optional `Secret_Vault`-encrypted `Cloudflare_BYOK_Client` (`cloudflare_status` / `cloudflare_purge` + `Perf_Cache_Bridge` integration), and white-label `seo_performance_executive` report in `generate_seo_report`.

= 5.3.0 =
* Performance Safety Bus, LCP/CLS Fixer, Asset Attribution & Media Jobs (Waves 3A–3B): Added `Perf_Runtime_Tweaks` (opt-in `enable_performance_module` + `WP_SEO_MCP_SAFE_MODE` / `kill_switch`, emojis/oEmbed/guest dashicons/safe WooCommerce cart-fragments diet, Speculation Rules with strict WooCommerce/admin exclusions, `lcp_fix_above_fold`, `lcp_image_preload_url`, `disable_elementor_google_fonts`, `force_font_display_swap`, and dependency-safe `conditional_dequeue_rules` with protected handle denylist), `Performance_Mutation_Handler` (`Atomic_Lock`, global cache purge, conflict-checked rollback), `manage_performance_optimizations` (with 5xx smoke-probe auto-rollback), `Perf_LCP_Media_Engine` & `audit_assets_and_lcp`, and resumable `Bulk_Job_Runner` jobs (`bulk_db_cleanup`, `bulk_broken_links`, `bulk_media_resize`).

= 5.2.0 =
* Scale, Content Intelligence & True Attribution (Waves 2A–2B): Upgraded `Content_Indexer` to cursor-based, column-projected streaming (`stream_indexed_rows()`, up to 5,000 graph nodes), added `Content_Similarity_Engine` ($O(N)$ inverted-index near-duplicate detection) and `Content_Disposition_Engine` (`KEEP`/`REFRESH`/`MERGE`/`REDIRECT_301`/`NOINDEX`/`PRUNE`), expanded Persian orthography auditing & lossless HTML-safe auto-fix proposals, added true WooCommerce Order Attribution (`organic_revenue_attribution`, HPOS + Classic), opt-in `Zero_Result_Search_Telemetry`, WooCommerce variation/lookup-table/brand audits & catalog-aware replacement matching, GSC/link evidence-prioritized 404 inspection, and GSC `segment_performance` by post type, editor, and template.

= 5.1.0 =
* Opt-In Performance Diagnostics & Cache Intelligence (Waves 1A–1B): Added unified `Snapshot_Store` (`wp_seo_mcp_snapshots`), `Safe_HTTP_Probe` (SSRF + WAF + loopback-safe probing), `Secret_Vault` encryption for PageSpeed Insights keys with an 8s shared-hosting timeout budget, `Perf_Server_Auditor` (PHP/OPcache/object-cache, `wp_options` autoload bloat with plugin attribution, DB bloat counters, WP-Cron & Action Scheduler queue health), `Perf_Cache_Bridge` (multi-cache conflict detection, read-only LiteSpeed/WP Rocket/FlyingPress config advisor, TTFB/compression/HTTP3 probe, WooCommerce transactional cache exclusion audit, and debounced post-mutation cache purge bridge), and the consolidated `audit_performance_health` MCP tool (`performance` profile). Zero frontend overhead when `enable_performance_module` is `false`.

= 5.0.0 =
* Commerce SEO Intelligence & Regression Guard (Waves 1–2): Added `inventory_demand_lifecycle` (HPOS-compatible WooCommerce stock/sales × GSC demand lifecycle recommendations with replacement matching) and `customer_voice_faq` (recurring buyer question extraction from product reviews) to `audit_woocommerce_seo`, plus `regression_guard` (before/after baseline invariant verification for `blog_public`, `noindex`, `canonical`, `slug`, and duplicate slugs) to `audit_site_health`.

= 4.3.0 =
* Technical Hygiene & Safe-Change Guard (Waves 1–2): Added `repair_internal_redirect_graph` to `manage_404_and_redirects` (in-memory redirect-chain flattening and staged internal link rewrites), `analyze_facet_surface` to `audit_indexability_conflicts` (WooCommerce/WordPress parameter classification and crawl-policy recommendations), `Blast-Radius Analyzer` (`analyze_blast_radius`) in `Preflight_Analyzer` (inbound links, nav menu references, WooCommerce stock, and GSC impact), and the one-click `recover_decaying_page` pipeline in `research_keywords` (`Content Decay` + `Blast-Radius` + `analyze_cluster` -> `compile_optimization_bundle`).

= 4.2.0 =
* Keyword Intelligence Waves A–D (`research_keywords` & Workspace UI): Added Persian Search Intelligence (lightweight stemmer, ZWNJ/colloquial normalization, bilingual synonym mapping, hybrid Token + 3-gram Jaccard clustering), 4-component explainable `opportunity_score`, WooCommerce `intent_mismatch` signals, `quick_wins` (strike-distance 5–20 with Title/H1 coverage checks), selective Depth-2 `analyze_cluster` with competitor HTML topic extraction and internal link sources, capability-based BYOK routing with `Serper_Provider` (SERP, PAA, Related Searches, `serp_content_resistance`), and the `Keyword Research Workspace` tab in `wp-admin` (filters, CSV/JSON export, 30-day `measure_batch_impact` feedback).
* PHP Compatibility: Lowered minimum supported PHP version from 8.3 to 8.1 (`Requires PHP: 8.1`).

= 4.1.0 =
* Security Hardening (Approval Portal & Read-Only Enforcement): Withheld raw approval tokens and passwordless portal URLs from MCP tool responses (`Client_Approval_Portal::redact_for_mcp()`) to eliminate AI self-approval; enforced `is_write_allowed()` and `technical_admin` scope on `stage_bundle(create_approval_link=true)`, blocked `Audit_Logger::apply_staged()` in `read_only` mode, and enforced plugin kill-switch (`enabled=false`), `read_only` mode, and license checks inside `Client_Approval_Portal` REST handlers.
* Security Hardening (OAuth 2.1 Consent Anti-Phishing): Prominently exposed the verified `redirect_uri` host domain, full redirect URI, an Unverified DCR Client badge, and an anti-phishing warning on the OAuth authorization consent screen.
* License Hardening: Removed production `WP_SEO_MCP_LICENSE_ENFORCE` constant and filter bypasses so non-CLI WordPress runtimes unconditionally enforce embedded Ed25519 signature verification.
* BYOK SEO Providers & Policy Engine (v4.1.0), Competitor Intelligence Engine (v4.0.0), Content Quality Analyzer (v3.10.0), and Keyword Discovery expansion (v3.9.0) unified under v4.1.0 release metadata.

= 3.8.0 =
* Keyword Intelligence & Topic Clustering Engine (`research_keywords`): Added Keyword_Intelligence_Engine and Tool_Keyword_Research (mine_gsc_gaps, cluster_and_map, expand_seed) built directly on GSC_Store, Content_Indexer, and Preflight_Analyzer with Persian/Latin ZWNJ morphological normalization, search-intent classification (transactional, commercial, informational, navigational), Jaccard clustering under an 8s budget, cannibalization detection, and optional 24h-cached Google Suggest expansion.
* Multi-Surface Optimization Bundle Compiler (`compile_optimization_bundle`): Added Optimization_Bundle_Compiler and Tool_Optimization_Bundle (lint_bundle, stage_bundle) supporting 1..25 heterogeneous operations (seo_meta, post_core, media_meta, elementor_widget, gutenberg_block, classic_html_node, schema_patch, internal_link, redirect) with a deterministic Pre-Commit SEO Linter (SERP pixel width, cross-bundle/site cannibalization, global_template_blast_radius warnings for elementor_library, live target locks), unified batch_id staging in Audit_Logger, and one-call Client_Approval_Portal link generation.
* Zero-Bloat Agency Upgrades: Added taxonomy term SEO & description editing (`list_taxonomy_terms` / `update_taxonomy_term_seo`) to `edit_site_and_meta_text`, redirect chain/loop healing (`heal_redirect_chains`) to `manage_404_and_redirects`, site-baseline-adjusted before/after batch impact reporting (`measure_batch_impact`, JSON/HTML/CSV) to `generate_seo_report`, and WPML/Polylang `translation_twins` discovery to `inspect_editable_surfaces`.

= 3.7.0 =
* Elementor Repeaters & Core Post Text (Wave 1): Expanded edit_elementor_text with scalar widgets (call-to-action, testimonial, alert, blockquote, counter, animated-headline, image custom caption) and declarative repeaters (accordion, toggle, tabs, icon-list, price-table) using <repeater>[<index>].<sub_field> paths; added edit_post_core_text (Post_Core_Mutation_Handler) for safe, Atomic_Lock-protected editing of post_title and post_excerpt with expected_hash and rollback.
* Gutenberg, Media Metadata & Schema Expansion (Wave 2): Expanded edit_gutenberg_blocks with core/list-item, core/quote, core/details, core/table cell editing, and core/image figcaption; extended update_media_alt to edit alt_text, title, caption, and description via media:fields; added Article, BlogPosting, HowTo, Service, and Organization to manage_schema_graph plus patch_entity_text for live JSON-LD text patching across Rank Math, Yoast, AIOSEO, SEOPress, and Native output.
* Unified Surface Discovery, Nav Menus & Opt-In Custom Meta (Wave 3): Added inspect_editable_surfaces for single-call page discovery across core, builder/block/HTML, SEO, media, schema, and custom meta; added edit_site_and_meta_text (Custom_Text_Mutation_Handler) for nav_menu_item labels and allowlisted scalar custom meta / ACF fields with security blocklist enforcement and Atomic_Lock rollback.

= 3.6.0 =
* Rendered Headings (H4–H6): Fixed Main_Content_Extractor and Tool_Rendered_Content (scope="main") to extract, count, and order H1–H6 headings accurately in DOM order while keeping sample arrays capped and preserving exact total counts.
* Elementor Theme Widgets & Widget Schema Map: Added centralized WIDGET_SCHEMA_MAP in Elementor_DOM_Helper (with wp_seo_mcp_elementor_widget_map filter), full support for WoodMart wd_title widgets (title, subtitle, after_title, and tag fields with dynamic-tag/Atomic locking), and exact Read-After-Write verify_written_state() verification in Elementor_Mutation_Handler.
* Atomic Batch Widget Updates: Added the batch_update_widgets action (1..20 widgets) to edit_elementor_text with All-or-Nothing pre-flight validation, dry_run preview, idempotency_key deduplication, Atomic_Lock concurrency protection, single-pass lossless saving, conflict-checked batch rollback, and a multi-row table diff renderer in Admin_Preview_Renderer.
* Classic HTML & Structural Blocks Tool: Added Classic_HTML_Service, Classic_HTML_Mutation_Handler, and the edit_classic_html_text MCP tool (list_nodes, preview_update, update_node, batch_update_nodes) with DOMDocument attribute/ZWNJ preservation, page-builder/shortcode/script guardrails, safe link sanitization, and opt-in structural post-type selection (such as cms_block) in Settings.

= 3.5.0 =
* Yoast SEO Integration: Added official YoastSEO() Indexable synchronization (Indexable_Post_Watcher / Indexable_Term_Watcher with Indexable_Repository + Indexable_Builder fallback and exception isolation, zero direct SQL) after meta, robots, social, and term updates; routed Yoast_Redirect_Adapter read/create/rollback operations through WPSEO_Redirect_Manager when Yoast SEO Premium is active.
* Shared Hosting Performance: Replaced unconditional frontend OAuth_Server loading with lightweight /.well-known/oauth-* lazy hooks; scoped OAuth_Server::maybe_serve_html_response() strictly to /seo-mcp/v1/ REST routes; enforced 8-second default time budgets with graceful partial reporting in Internal_Link_Engine and Incident_Triage_Engine.
* Multisite Governance: Defined WP_SEO_MCP_MULTISITE_POLICY=per_site_only, blocked Network Activation before dbDelta with admin/network notices, and made deactivation and uninstall cleanup iterate all Multisite subsites safely via switch_to_blog()/restore_current_blog().

= 3.4.0 =
* MCP Protocol: Added hybrid Stateful/Stateless Mcp-Session-Id persistence (actor-bound transients on initialize) and real session teardown on HTTP DELETE.
* Webhooks & SSRF: Replaced synchronous webhook dispatch on internal hooks with a bounded atomic Outbox (wp_seo_mcp_webhook_outbox) featuring idempotency deduplication, exponential backoff retries, and WP-Cron processing; hardened SSRF guards across Webhook_Dispatcher and Tool_Site_Health with DNS A+AAAA inspection, IPv6/IPv4-mapped private range blocking, fail-closed DNS handling, and per-hop redirect validation.
* Retention & Telemetry: Added an atomic-locked daily retention cron (wp_seo_mcp_daily_retention) pruning old finalized logs, GSC rows, expired OAuth tokens, bot hits, and completed bulk jobs with deactivation/uninstall cleanup; rewrote AI_Bot_Telemetry::get_summary() with SQL GROUP BY to eliminate the silent 500-row truncation ceiling.

= 3.3.1 =
* Policy: Officially raised minimum supported PHP version to 8.3 with runtime activation and bootstrap version guards.
* Security (OAuth 2.1): Added atomic DCR rate limiting with trusted-proxy CIDR validation, removed silent client eviction at capacity (returns 503), enforced strict scope validation with read_only least-privilege default on omitted scopes, bound consent POSTs to single-use server-side auth_req_id transients, rejected deleted-user OAuth access/refresh tokens without bound_user_id fallback, and added owner-verified DB locks with transactional fencing across all OAuth store writes.
* Reliability (Mutation Bus): Added STATUS_APPLY_MISMATCH in Audit_Logger so strict_verify failures never silently reset mutated rows to pending; fixed Elementor Atomic V4 e-image alt rollback conflict detection; unified all live_safe mutations through Audit_Logger::execute_live_mutation().
* Core & Portal: Extracted shared owner-verified Atomic_Lock for maybe_upgrade_db(); upgraded Client_Approval_Portal to pending -> claimed -> completed/failed state machine with indexed batch lookup and no-store/no-referrer headers; fixed lookback_days in wp_seo_mcp_fleet_health_snapshot and hooked wp_abilities_api_categories_init in bootstrap().

= 3.3.0 =
* Added MainWP / Agency Fleet Bridge filters and native WooCommerce Sales x GSC revenue intelligence.
