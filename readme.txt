=== WP SEO MCP ===
Contributors: customdeveloper
Tags: seo, mcp, ai, rank-math, yoast, elementor, gutenberg, woocommerce
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 8.3
Stable tag: 3.3.1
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

== Changelog ==

= 3.3.1 =
* Policy: Officially raised minimum supported PHP version to 8.3 with runtime activation and bootstrap version guards.
* Security (OAuth 2.1): Added atomic DCR rate limiting with trusted-proxy CIDR validation, removed silent client eviction at capacity (returns 503), enforced strict scope validation with read_only least-privilege default on omitted scopes, bound consent POSTs to single-use server-side auth_req_id transients, rejected deleted-user OAuth access/refresh tokens without bound_user_id fallback, and added owner-verified DB locks with transactional fencing across all OAuth store writes.
* Reliability (Mutation Bus): Added STATUS_APPLY_MISMATCH in Audit_Logger so strict_verify failures never silently reset mutated rows to pending; fixed Elementor Atomic V4 e-image alt rollback conflict detection; unified all live_safe mutations through Audit_Logger::execute_live_mutation().
* Core & Portal: Extracted shared owner-verified Atomic_Lock for maybe_upgrade_db(); upgraded Client_Approval_Portal to pending -> claimed -> completed/failed state machine with indexed batch lookup and no-store/no-referrer headers; fixed lookback_days in wp_seo_mcp_fleet_health_snapshot and hooked wp_abilities_api_categories_init in bootstrap().

= 3.3.0 =
* Added MainWP / Agency Fleet Bridge filters and native WooCommerce Sales x GSC revenue intelligence.
