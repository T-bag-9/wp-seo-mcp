# WP SEO MCP Agency Hub — Technical Architecture Blueprint (v3.0.0)

## 1. Architectural Boundary & Rationale

**WP SEO MCP (WordPress Plugin v3.0.0)** is intentionally self-contained PHP with near-zero frontend overhead, designed to run reliably on shared hosting without external binaries or heavy cron crawlers.

**WP SEO MCP Agency Hub** is the companion cloud control plane that sits **outside** WordPress PHP and connects to 1 to 500+ client sites over the plugin's Wave 14A Federation Protocol (`OAuth 2.1` / `Agency Scoped Tokens`, `wp-seo://site/health-snapshot`, and HMAC-SHA256 outbound webhooks).

### Why Offload These Capabilities to the Cloud Hub?
1. **Shared-Hosting Safety:** Headless browser rendering (Chromium/Playwright) and cross-site fleet orchestration cannot run inside PHP shared hosting without timeouts or memory exhaustion.
2. **True Anti-Cracking Commercial Moat:** Copying a GPL/PHP plugin ZIP cannot replicate cloud-executed capabilities (Fleet Control Plane, Browser AXO Runner, Scheduled Anomaly Watchdog, Cross-Client Benchmarking, and Signed Entitlements).
3. **Recurring Agency Value:** Agencies manage 10–100+ sites and need a single federated MCP endpoint, unified client approval queues, and automated anomaly triage.

---

## 2. System Topology & Component Architecture

### 2.1 Core Cloud Services
* **API Gateway & Federated MCP Router (Node.js / TypeScript or Go)**
  * Exposes a single multi-site MCP endpoint (`/v1/mcp`) to AI clients (Gemini, Claude, Cursor) with tenant-scoped OAuth 2.1.
  * Routes per-site tool calls to the target WordPress site's `/wp-json/seo-mcp/v1/mcp` using the site's encrypted `Agency Scoped Token` or OAuth 2.1 refresh token.
* **Fleet State & Polling Coordinator**
  * Periodically reads `wp-seo://site/health-snapshot` (SQL-only on WordPress, 0 loopback HTTP) using `hub_monitor` role tokens.
  * Compares the returned `etag` (`24-char SHA-256`) against the last stored snapshot; skips full ingestion when unchanged.
* **Webhook Ingestion Service**
  * Public HTTPS endpoint (`/v1/webhooks/ingest`) receiving outbound events from `Webhook_Dispatcher` (`mutation.applied`, `mutation.staged`, `mutation.verification_mismatch`, `bulk.step_applied`, `anomaly.detected`).
  * Verifies `X-WP-SEO-MCP-Signature` (`sha256=HMAC_SHA256(timestamp + "." + raw_body, signing_secret)`) and rejects timestamps outside a ±300s replay window.
  * Deduplicates via `X-WP-SEO-MCP-Delivery` (`dlv_*`) in Redis before enqueueing downstream notifications (Slack, Email, Telegram, Dashboard).
* **Distributed Job Queue & Scheduler (BullMQ / Redis or Cloud Tasks)**
  * Schedules per-site GSC sync (`web` + `generativeAi`), `architecture_graph` rebuilds, `impact_watchdog` checks, and `Browser AXO` audits with per-site concurrency limits (`max_concurrent = 1` per WordPress host to protect shared hosting).
* **Browser AXO Runner Pool (Playwright + Headless Chromium)**
  * Isolated ephemeral containers (no persistent cookies/state between tenants) with strict egress SSRF filtering (blocking RFC 1918, link-local `169.254.0.0/16`, and loopback).
* **License & Entitlement Authority**
  * Issues Ed25519-signed short-lived entitlement tokens (JWT) tied to `agency_id`, `plan_tier`, `max_sites`, and `axo_credits`.

### 2.2 Multi-Tenant Data Isolation
* **Database:** PostgreSQL with **Row-Level Security (RLS)** enforced on `agency_id` for all tables (`sites`, `site_snapshots`, `webhook_deliveries`, `axo_reports`, `approval_batches`, `audit_events`).
* **Secrets Management:** Per-site WordPress tokens and webhook `whsec_*` signing secrets encrypted at rest using envelope encryption (KMS + per-tenant DEK). Never logged or returned in plaintext after initial binding.
* **Blast-Radius Control:** Each WordPress site is bound by its immutable `site_id` (`site_<16hex>` from `wp_seo_mcp_site_id`) + `home_url`. Site-level RBAC maps agency team members to WordPress `Auth::ALLOWED_AGENCY_ROLES` (`hub_monitor`, `agency_auditor`, `agency_operator`, `owner`).

---

## 3. Federation Protocol Contract (Plugin v3.0.0 <-> Agency Hub)

### 3.1 Onboarding Handshake
1. Agency admin creates a site connection in Hub and receives a one-time onboarding state + Hub webhook URL (`https://hub.example.com/v1/webhooks/ingest`).
2. Site connects via **OAuth 2.1 (PKCE + DCR)** or an **Agency Scoped Token** (`Auth::create_agency_token_record()`).
3. Hub reads `wp-seo://site/profile` and `wp-seo://site/health-snapshot` to record `site_id`, `active_adapter`, `plugin_version`, `execution_mode`, and initial `etag`.
4. Hub registers a webhook via `generate_seo_report(action="manage_webhooks", webhook_mode="register")` and stores the one-time `signing_secret` (`whsec_*`) in KMS.
5. Hub validates end-to-end delivery via `webhook_mode="test_ping"` and verifies HMAC signature + timestamp.

### 3.2 Fleet Monitoring Loop
* **Polling Cadence:** Every 15–60 minutes (plan-dependent), Hub calls `resources/read` on `wp-seo://site/health-snapshot`.
* **Immediate Alerting:** Critical events (`mutation.verification_mismatch`, `anomaly.detected`, `mutation.staged` with `risk_level=high`) arrive in real time via HMAC webhooks without waiting for polling.
* **Cross-Site Triage:** Hub aggregates `alerts[]`, `health_score`, `queue.stale_count`, `gsc.clicks_period`, and `gsc.ai_clicks_period` across all 30+ sites to surface regressions and shared technical issues.

### 3.3 Federated Client Approval Flow
* When an agent stages a bulk job on Site #12 (`batch_id`), WordPress fires `mutation.staged`.
* Hub calls `generate_seo_report(action="create_approval_link", batch_id=...)` to obtain the one-time HMAC-signed passwordless approval URL and dispatches a white-labeled notification to Site #12's client.
* Once the client approves on WordPress, `mutation.applied` / `bulk.step_applied` notifies Hub to close the ticket and schedule a 14-day `impact_watchdog` check.

---

## 4. Browser-Based Agent Experience Optimization (Browser AXO)

PHP HTML parsing cannot evaluate client-side JavaScript rendering, ARIA accessibility trees, or interactive agent blockers. The Hub's **Browser AXO Runner** fills this gap without touching WordPress hosting resources.

### 4.1 Execution Pipeline
1. **Trigger:** On-demand via Hub MCP tool or scheduled weekly for key commercial/landing URLs.
2. **Render:** Playwright loads the URL in both **Mobile** (`390x844`, touch) and **Desktop** (`1440x900`) viewports, waiting for `networkidle` (hard timeout 15s, max 10MB transfer).
3. **Artifact Capture:**
   * Final hydrated DOM vs initial server HTML diff (JS dependency ratio).
   * Full Chromium **Accessibility Tree (`page.accessibility.snapshot()`)**.
   * Interactive element map (buttons, links, forms, inputs, `<details>`, modal traps).
   * E-commerce signals (visible price, currency, stock badge, add-to-cart button reachability vs JSON-LD `Product`/`Offer`).
   * Console errors, blocked first-party resources (`robots.txt` / CORS), and layout shifts.

### 4.2 AXO Diagnostic Dimensions (Advisory, Evidence-Based)
| Dimension | What Browser AXO Measures | Example Findings |
|---|---|---|
| **Main Content Hydration** | Ratio of primary text visible in initial HTML vs JS-only hydration | `js_gated_primary_content`, `empty_initial_dom` |
| **Accessibility Tree Clarity** | Semantic landmarks (`main`, `nav`, `h1`), unnamed interactive controls, broken ARIA roles | `unnamed_cta_button`, `missing_main_landmark` |
| **Interactive Reachability** | Clickable CTAs, form field labels, cookie/modal overlays obscuring main content | `modal_blocks_viewport`, `unlabeled_form_inputs` |
| **Commerce Agent Parity** | Visible rendered price/stock/variant selector vs WooCommerce `Product` JSON-LD | `rendered_price_ui_schema_drift`, `disabled_add_to_cart_on_instock` |
| **Automated Browser Friction** | Infinite scroll traps, CAPTCHA walls on public content, broken client-side hydration | `captcha_blocks_public_content`, `hydration_console_errors` |

---

## 5. Online Anti-Cracking Licensing & Entitlement Architecture

A purely client-side license key check in PHP can always be patched out of a distributed ZIP. Version 3.0.0 uses a **Hybrid Open-Core + Cloud-Bound Entitlement** model:

### 5.1 Tier Split
* **Core Plugin (Self-Hosted WordPress):** Full MCP server, OAuth 2.1, Multi-Adapter SEO, Staging/Rollback, Read-After-Write Verification, Site Architecture Graph, AI Crawler Governance, and Federation Protocol.
* **Pro / Agency Cloud Entitlements (Server-Enforced on Hub):**
  1. **Multi-Site Fleet Control Plane** (10 / 50 / Unlimited sites).
  2. **Browser AXO Runner** (metered monthly Playwright renders).
  3. **Automated Watchdog & Anomaly Alerting** (24/7 webhook ingestion + Slack/Email/Telegram routing).
  4. **Signed Cloud Update Channel & Priority Playbook Registry**.

### 5.2 Cryptographic Verification & Anti-Abuse Controls
* **Asymmetric Signing (Ed25519):** Hub signs short-lived license entitlement JWTs (TTL 24h) using a private Ed25519 key; the public key verifies entitlements without exposing signing material.
* **Site Binding:** Each entitlement binds to `site_id` (`wp_seo_mcp_site_id`) + normalized `site_url` hash; cloning a site database to a new domain invalidates the binding and requires re-activation within seat limits.
* **Server-Side Gatekeeping:** All metered/cloud operations (Fleet aggregation, Browser AXO renders, scheduled fleet watchdogs) execute on Hub infrastructure where entitlements, seat counts, and rate quotas are enforced server-side—making nulled ZIP copies ineffective for cloud features.
* **Graceful Degradation:** If a cloud license expires or Hub is temporarily unreachable, the local WordPress site never breaks—existing SEO metadata, schema, redirects, and local MCP read/write safety continue functioning uninterrupted.

---

## 6. Security & Compliance Checklist for Hub Implementation
- [ ] Enforce TLS 1.3 on all Hub endpoints and WordPress outbound calls.
- [ ] Validate `X-WP-SEO-MCP-Signature` with constant-time comparison (`crypto.timingSafeEqual`) before JSON parsing.
- [ ] Enforce SSRF egress firewall on both Webhook Tester and Playwright Browser AXO containers (deny private/metadata IP ranges at DNS + socket layer).
- [ ] Store per-site tokens and `whsec_*` secrets with KMS envelope encryption; support instant single-site revocation.
- [ ] Isolate Playwright browser contexts per request (`browser.newContext()`) with disabled local file access and strict CPU/RAM cgroups.
- [ ] Maintain immutable per-agency audit logs of every federated mutation, approval link, and rollback.
