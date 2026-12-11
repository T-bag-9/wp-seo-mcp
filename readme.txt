=== WP SEO MCP ===
Contributors: customdeveloper
Tags: seo, mcp, ai, rank-math, yoast, elementor, gutenberg, woocommerce
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 8.3
Stable tag: 3.5.0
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
* PHP 8.3 or higher (tested against PHP 8.3, 8.4, and 8.5; forward-compatibility tested on PHP 8.6)
* HTTPS enabled for non-local MCP and OAuth 2.1 connections
* WordPress Multisite: Supported via per-site activation only (Network Activation is intentionally blocked to enforce per-site credential, OAuth, GSC, and database table isolation)

== Changelog ==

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
