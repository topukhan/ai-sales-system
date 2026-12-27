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
- Support long-term open-source and multi-agent engineering maintainability through clear module boundaries and repo-resident memory.

## 4. First-Release Scope (Mandatory)
- **All three channels share one sales domain** (never three separate sales systems):
  1. Website embedded assistant
  2. Facebook Messenger
  3. WhatsApp
- **Merchant dashboard** (individual merchant scope — NOT a platform-wide superadmin dashboard):
  - Shops, products, catalog, manual/synced availability & inventory workflows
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

## 8. Locked M1 Policy Baseline & Remaining Open Business Decisions
- **Locked Policy Baseline (`P01–P08`, 2026-12-27):** See [docs/product/BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md) and [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) — covers refunds (P01), unknown→`HUMAN` + admin AI/HUMAN control (P02), configurable handoff timeout with single idempotent apology & no auto-return (P03), AI never verifying payment / screenshot ≠ verified / admin confirms (P04), normalized phone primary + conversation ID + duplicate=warning (P05), external authority with verified idempotent stale-protected webhooks (P06), order never delete / cancel only (P07), and scoped RBAC-ready with full RBAC deferred (P08).
- **Remaining `OPEN` business decisions (Topu approval required before M1 Phase B):**
  1. **D1:** Data retention & customer/Meta data-deletion execution vs P07 (recommended: anonymize/redact PII while preserving immutable non-PII order/audit records).
  2. **D2:** Minimal role capability split under P08 (`owner`/`admin` vs `staff` permissions).
  3. **D3:** First-release merchant handoff alert channel (recommended: dashboard inbox indicator only; email/push deferred).
