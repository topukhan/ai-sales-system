# Product Intent (`INTENT.md`)

> **Authority:** Authoritative product-intent document (Master Prompt §12–§13.3). Only explicit owner-approved business decisions and approved ADRs outrank this file. Do not invent missing business requirements.

## 1. Product
An **open-source (MIT), multi-tenant AI Sales Assistant platform** built as a modular monolith. Merchants retain full ownership of their businesses, websites, channels, and customer relationships while connecting AI-assisted sales conversations across their merchant-owned channels.

## 2. Target Users
- **Merchants (business owners & non-technical operators):** Website sellers, Facebook Messenger sellers, WhatsApp sellers, social-media advertising sellers, and multi-channel merchants.
- **Merchant team members:** Staff/admins handling human handoff, inbox replies, catalog updates, and order confirmation within tenant-scoped permissions.
- **End customers:** Shoppers interacting over a merchant's Website widget, Facebook Messenger Page, or WhatsApp Business number (including Bangla, Banglish, and English speakers).

## 3. Business Goals
- Deliver accurate, catalog-grounded AI sales conversations without inventing products, prices, stock counts, delivery charges, or policies.
- Convert customer conversations into validated, merchant-authorized orders with explicit pricing/COD breakdowns.
- Enable seamless human handoff when customers request a human or business rules require merchant intervention.
- Keep onboarding and operations merchant-first (guided setup, OAuth wherever supported, safe defaults, progressive disclosure).
- Show each merchant, from their own chats and orders, where sales are won or lost. (Topu, 2026-12-28. Reports come after the first release; until then the system only keeps the facts they need.)
- Support long-term open-source and multi-agent engineering maintainability through clear module boundaries and repo-resident memory.

## 4. First-Release Scope (Mandatory)
- **All three channels share one sales domain** (never three separate sales systems):
  1. Website embedded assistant
  2. Facebook Messenger
  3. WhatsApp
- **Merchant dashboard** (individual merchant scope — NOT a platform-wide superadmin dashboard):
  - Shops, products, catalog, CSV product import, manual availability & inventory workflows (sync from a merchant's external system follows the first release — Topu, 2026-12-28)
  - Customers, conversations (inbox), orders, human handoff
  - Team members & permissions
  - Connected channels & merchant-owned AI provider configuration
  - Business-specific pricing, delivery zones, COD/advance policies, and assistant behavior
- **Core backend guarantees:** Tenant isolation, queued/idempotent webhook and AI processing, provider-neutral AI layer, typed conversation state machine, server-authoritative order pricing.

## 5. Non-Goals (Deferred Beyond First Release)
- Platform-wide superadmin dashboard, SaaS billing/subscriptions, hosted multi-tenant platform management.
- Full ERP / exact warehouse inventory accounting, reservation, or ledger reconciliation (unless explicitly modeled later).
- Microservices or distributed-system architecture.
- Separate codebases/applications per merchant business type.

## 6. Core Business & Product Principles
1. **Ecosystem-first engineering:** Prefer mature Laravel 13 first-party packages, official SDKs (e.g., Laravel AI SDK), and vetted community libraries over hand-rolled infrastructure; document Adopt/Reject/Defer rationale.
2. **Merchant-first engineering:** Usable by non-technical business owners; prefer OAuth and guided authorization over manual token entry wherever external platforms support it; never promise OAuth where unsupported.
3. **Authoritative backend validation:** AI proposes structured data and replies; backend domain rules and catalog/pricing services are the sole authority for prices, availability, discounts, waivers, and order mutations.
4. **Merchant-owned integrations:** Merchants control their own AI provider credentials, Facebook Pages, WhatsApp Business numbers, and websites. Secrets are encrypted at rest and never exposed in logs, browser responses, or Git.

## 7. Locked Architectural Direction
- **Modular monolith:** Cohesive business modules, explicit contracts/adapters, single deployable application (`Controller -> Application -> Domain -> Infrastructure` + screen-by-screen Vue frontend).
- **Business hierarchy:** `TENANT -> MULTIPLE SHOPS -> CHANNELS` (explicit relationships; never assume 1 tenant = 1 shop or 1 shop = 1 channel).
- **Tenant isolation:** Explicit server-side tenant context resolution, centralized scoping, composite/tenant-safe persistence, RBAC authorization, tenant-safe queue and webhook processing, and cross-tenant denial tests.
- **Separated responsibilities:**
  - **Catalog vs Inventory vs Product Sources:** Distinct models; manual stock updates (`in_stock`/`low_stock`/`out_of_stock`) are never represented as exact inventory accounting.
  - **Customer Identity across channels:** Separate internal customer identity, channel identity, external platform IDs, conversations, and explicit verified identity-linking rules (never auto-merge on weak identifiers).
  - **Advertising Attribution:** Modeled separately from customer identity and orders (campaign, ad, source, referral, tracking params, entry channel, attribution events).
  - **Orders are not inventory:** Orders represent commercial agreements with merchant-configurable payment policies (COD, full advance, partial advance) and do not silently deduct inventory.
- **Provider-neutral AI & typed conversation state machine:** Separate AI transport, prompt versioning, context preparation, explicit state machine with typed slots (distinguishing AI-inferred, customer-provided, merchant-verified, and authoritative data), validation, tools, and channel delivery.
- **Queues & webhook reliability:** Inbound webhooks verify signatures/identities, persist idempotent events, dispatch queued jobs, and return promptly; duplicate events/retries produce no duplicate business effects.

## 8. Locked M1 Policy Baseline (`P01–P08`) & Decisions (`D1–D3`)
- **Locked Policy Baseline (`P01–P08`, 2026-12-27):** See [docs/product/BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md) and [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) — refunds merchant-policy only else handoff / AI never approves (P01), one unknown question → merchant answers while AI continues; refund beyond policy, complaint, human request or takeover → `HUMAN`; admin AI/HUMAN control + `HUMAN` blocks AI with pre-send recheck (P02), configurable handoff timeout with single idempotent apology & no auto-return (P03), AI never verifies payment / claim≠verified / order `PENDING` until a person approves / unpaid advance never blocks the order (P04), normalized phone primary + conversation ID + duplicate=warning (P05), external authority with verified idempotent stale-protected webhooks (P06), order never delete / cancel only (P07), and scoped RBAC-ready with full RBAC deferred (P08).
- **Locked Decisions (`D1–D3`, 2026-12-27):**
  - **Amended by Topu on 2026-12-28:** P02 and P04 as worded above. Full text in BUSINESS_RULES.md.
  - **D1:** Merchant site/DB is merchant-owned; exact data fetched/synced via secure API with external system authoritative; no website ⇒ our DB authoritative; **no anonymization engine in M1**; order cancel-only.
  - **D2:** `Owner` (full tenant), `Admin` (delegated), `Staff` (assigned scope: tenant / multi-shop / shop); full RBAC deferred.
  - **D3:** Inbox handoff indicator + unanswered count + takeover status + timeout/apology status only; **no notification center**.
- **Open Business Decisions:** None blocking M1 (`P01–P08` and `D1–D3` locked; full RBAC, notification center, anonymization engine, and SaaS billing remain explicitly deferred).
