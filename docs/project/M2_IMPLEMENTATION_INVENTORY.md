# M2 Implementation Inventory (`M2_IMPLEMENTATION_INVENTORY.md`)

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Node:** `M2.1 — Audit & Implementation Inventory` (read-only audit; zero business logic, zero architecture changes, zero secrets)
- **Baseline:** `main` at `c5cfc0a` (M1 PR #1 merged); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **Authoritative Inputs:** [INTENT.md](../../INTENT.md), [ADR 0006](../decisions/0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md), [ADR 0008](../decisions/0008-policy-grounding-and-ai-tool-boundaries.md), [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md), [CRITICAL_FLOWS.md](../architecture/CRITICAL_FLOWS.md), [GOLDEN_TEST_SPECS.md](../engineering/GOLDEN_TEST_SPECS.md)

---

## 1. Current Repository & Toolchain Snapshot (`platform/` at `c5cfc0a`)
- **Runtime / Framework:** Already on **Laravel 13 (`laravel/framework: ^13.17`)**, **PHP `^8.3`** (local VM: PHP 8.3.6 w/ `bcmath`, `pdo_mysql`, `pdo_sqlite`, `openssl`, `curl`, `mbstring`; Composer 2.11.2), **PHPUnit `^12.5.12`**, **Laravel Pint `^1.27`**, **Vue `^3.5.48`**, **Vite `^8.0.0`**, **Tailwind CSS `^4.0.0`**, Node 22.
- **Missing M2 Packages (not yet installed):** `larastan/larastan`, `inertiajs/inertia-laravel` + `@inertiajs/vue3`, `typescript` + `vue-tsc`, and `laravel/ai` (deferred to M2.7 spike behind `AiGatewayContract`).
- **Backend (`platform/app/` — 43 files):** Flat v1 layout (`Ai/` 4, `Conversation/` 2, `Http/Controllers/` 13, `Http/Middleware/` 2, `Messenger/` 3, `Models/` 11, `Orders/` 4, `Policies/` 3, `Providers/` 1). **Zero** `Domain/`, `Application/`, `Infrastructure/`, `Jobs/`, or `Events/` layers.
  - **Oversized v1 classes (>300-line threshold):** `SalesConversationService.php` (1,263 lines), `DeterministicOrderExtractor.php` (311 lines).
- **Database (`platform/database/migrations/` — 17 files):** 11 custom domain tables (`merchants`, `merchant_user`, `products`, `widgets`, `conversations`, `messages`, `audit_logs`, `orders`, `order_items`, `delivery_zones`, `messenger_pages`) + Laravel defaults (`users`, `sessions`, `cache`, `jobs`, `failed_jobs`).
- **Frontend (`platform/resources/` — 8 JS/Vue, 9 Blade; `public/widget.js` 3.1 KB):** Plain JS Vue 3 SFCs mounted into `dashboard.blade.php`; oversized `Inbox.vue` (1,054), `Dashboard.vue` (748), `Orders.vue` (399). Reusable: `public/widget.js`, `resources/views/legal/*`, `UI_DESIGN.md`.
- **Tests & CI:** 27 PHPUnit files (164 tests) + 6 Python evals. `.github/workflows/ci.yml` runs `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`, Vite build, `php artisan test` (**SQLite only**), and `php artisan migrate:fresh --force` on MySQL 8.4 (tests do **not** run on MySQL 8.4 yet; Pint/Larastan not in CI).

---

## 2. M1 Requirements vs Existing Code Mapping

| M1 Requirement (ADR / Spec) | Status | Existing Artifact(s) in `platform/` | Exact Gap vs M1 Design | Target Node |
|---|---|---|---|---|
| **Tenant -> Shops -> Channels** 25-table MySQL 8.x composite `(id, tenant_id)` FKs (`ADR 0006` §1) | **Replace / Missing** | 11 flat `merchants`-scoped tables (`2026_12_25_000001..14`) | 18 new/renamed tables (`tenants`, `shops`, `tenant_memberships`, `membership_shop_scopes`, `shop_policies`, `ai_provider_configs`, `channels`, `webhook_events`, `product_sources`, `product_variants`, `availability_records`, `customers`, `channel_identities`, `identity_link_events`, `ad_attributions`, `conversation_slots`, `handoff_episodes`, `order_payment_submissions`) + 7 refactored tables (`products`, `conversations`, `messages`, `audit_logs`, `orders`, `order_items`, `delivery_zones`) needing full composite FKs | **2.2** |
| **Fail-closed `TenantContext`/`ShopContext` + D2/P08 Role×Scope Policies** (`ADR 0006` §2–3) | **Replace** | `User::currentMerchant()` (session fallback), 3 Policies (`Conversation`, `Order`, `Product` checking `tenant_id` only) | Silent `first()` fallback; zero `Owner`/`Admin`/`Staff` role checks; zero `shop_id` scope enforcement (`404` out-of-scope); missing Policies on secrets/channels/pricing/sources/shops/audit | **2.3** |
| **Queue Worker `TenantAwareJob` + `finally` reset** (`ADR 0006` §4) | **Missing** | Laravel `jobs`/`failed_jobs` migrations only; zero `app/Jobs/` | No `JobTenantContext` DTO, no `EnsureJobTenantContext` middleware, no worker entity re-verification or `finally` clear | **2.3 / 2.5** |
| **Merchant-Owned External API / `INTERNAL` Authority & Stale-Event Sync** (`ADR 0009` §3, `CRITICAL_FLOWS` Flow C) | **Missing** | `ProductController` manual availability + CSV import (`165` lines) | No `product_sources`, no `EXTERNAL_API` vs `INTERNAL` enforcement (`422`/`409`), no raw-body HMAC sync webhook, no `lockForUpdate` `source_version`-first / `occurred_at`-fallback stale guard | **2.4** |
| **Queued Idempotent Webhooks (Messenger, WhatsApp, Widget)** (`CRITICAL_FLOWS` §1–2) | **Refactor / Missing** | `MessengerWebhookController` (`31`), `MessengerWebhookService` (`242`, sync), `GraphMessengerClient` (`135`), `PublicWidgetController` (`155`, sync) | Sync LLM/Graph inside HTTP request; no `webhook_events` table; **WhatsApp adapter 100% missing**; no unified `InboundChannelMessageDTO` -> queued ingestion | **2.5** |
| **D3 Minimal Inbox & Scoped Operations** (`ADR 0007` §4, `D3`) | **Refactor** | `InboxController` (`207`), `Inbox.vue` (`1,054`) | No `shop_id` filter/D2 scope, no `HandoffEpisode` timeout/apology status, no `unanswered_handoff_count` / `takeover_status`, missing `q`/channel filters noted in v1 handoff | **2.6** |
| **Conversation/Handoff Core, `HUMAN` Blocks AI, Pre-Send Recheck, `P03` Timeout** (`ADR 0007`) | **Replace** | `SalesConversationService` (`1,263`), `ConversationState` (`88`) | Untyped JSON `_mode`/flags; no `HandoffEpisode` table; no pre-send `lockForUpdate` recheck; no `P03` timeout scheduler or unique `handoff_apology:{conv}:{ep}` | **2.7** |
| **Policy Grounding, `AiGatewayContract`, Tool Allowlist, Post-Output Guard** (`ADR 0008`) | **Replace** | `AiProvider` (`15`), `GeminiProvider` (`137`), `FakeProvider` (`54`) | Prompts/catalog/HTTP mixed in `GeminiProvider`; no `ShopPolicy` versioning (`policy_version`, `refund_policy_text`), no tool allowlist/forbidden-tool boundary, no post-output validator, `laravel/ai` spike pending | **2.7** |
| **Orders (`P05` Phone+Warning, `P04` Payment Proof, `P07` Cancel-Only)** (`ADR 0009` §1–2) | **Refactor** | `OrderService` (`132`), `OrderCaptureService` (`182`), `DeterministicOrderExtractor` (`311`), `OrderController` (`69`), `PricingController` (`69`) | No `customers`/`channel_identities`/`ad_attributions` split; no `normalized_phone` + `duplicate_phone_warning`; no `OrderPaymentSubmission(SUBMITTED)` + `Owner`/`Admin`-only `VERIFIED`; no `payment_status` confirm guard (`422`) or strict allowlist transition lock | **2.8** |
| **46 M1 Deterministic Tests + MySQL 8.x CI + Static Analysis** (`GOLDEN_TEST_SPECS.md`) | **Partial** | 27 PHPUnit files (164 tests, SQLite), 6 Python evals, `ci.yml` | 0 of 46 M1 specs (`NT` 8, `CH` 10, `PA` 10, `OS` 10, `CI` 8) implemented; CI does not run tests against MySQL 8.4; no Pint/Larastan gate; legacy Python retirement deferred until 6 evals migrated | **2.9** |

---

## 3. Gaps & Prioritized Risks for M2.2–M2.10
| Priority | Gap / Risk | Concrete Impact | Mitigation Node |
|---|---|---|---|
| **P0** | SQLite CI hides MySQL 8.x composite FK & `lockForUpdate` bugs | `NT-08` cross-tenant FK leaks and race conditions slip past SQLite tests | **2.2 / 2.9** (run MySQL 8.4 test job in `ci.yml`) |
| **P0** | Missing `Owner`/`Admin`/`Staff` + `Shop` Policies on 8+ controllers | `Staff` could mutate secrets, channels, policies, pricing, or view unassigned shops | **2.3** (`TenantContext`/`ShopContext` + full Policy suite) |
| **P0** | Sync webhook/widget execution without pre-send `lockForUpdate` recheck | In-flight AI reply sent after human takeover (`P02` violation) or Meta webhook timeouts | **2.5 / 2.7** (queued `TenantAwareJob` + pre-send recheck) |
| **P1** | `SalesConversationService` (1,263 lines) & `Inbox.vue` (1,054 lines) god-files | High regression risk if patched in place instead of decomposed into modular monolith layers | **2.6 / 2.7 / 2.8** (`Controller -> Application -> Domain -> Infra`) |
| **P1** | `laravel/ai` runtime per-merchant BYOK key switching unverified | Wrong SDK lock could break merchant-owned encrypted keys (`ADR 0008`) | **2.7** (bounded spike behind `AiGatewayContract`; fallback thin `Http` client) |
| **P1** | Missing WhatsApp Cloud API adapter & external merchant sync webhook | First-release 3-channel parity & `D1`/`P06` external authority unfulfilled | **2.4 / 2.5** |
| **P2** | Plain JS Vue mount vs Inertia.js v2 + strict TypeScript | Refactoring frontend without breaking existing 164 v1 tests during M2 | **2.6 / 2.9** (incremental migration; keep `public/widget.js` standalone) |
| **P2** | Legacy Python prototype (18 files, 1,031 lines) still in repo | Confuses onboarding until 6 golden evals migrate to Laravel & Topu approves removal | **2.9 / 2.10** |

---

## 4. Sequenced M2 Execution Map & Per-Node Reviewer Gates
| Node | Scope | Mandatory Gate Tests / Exit Evidence |
|---|---|---|
| **2.1 (Current)** | Audit & `M2_IMPLEMENTATION_INVENTORY.md` | Docs only; zero logic/arch changes; CI green |
| **2.2** | Schema, MySQL 8.x composite FK migrations & Eloquent models (25 tables) | MySQL 8.4 `migrate:fresh` + `NT-08` composite FK proof |
| **2.3** | Auth, fail-closed `TenantContext`/`ShopContext`, D2 Policies, `TenantAwareJob` middleware | `NT-01`–`NT-07` pass (401/403/404/worker `finally` reset) |
| **2.4** | Merchant integration (`ProductSource` `EXTERNAL_API`/`INTERNAL`, HMAC sync, Flow C stale guard) | `OS-06`–`OS-09` (incl. clock-skew higher-version test) |
| **2.5** | Queued webhooks/HMAC/dedup (Website, Messenger, WhatsApp thin adapters -> shared DTO) | `CI-01`–`CI-08` (signature, dedup, 24h window, secret hygiene) |
| **2.6** | D3 Minimal Inbox backend + scoped UI indicators (handoff/unanswered/takeover/timeout) | `CH-09`, `CH-10` (zero notification center, D2 scope) |
| **2.7** | AI + Handoff core (`AiGatewayContract` + `laravel/ai` spike, `HUMAN` block, pre-send recheck, `P03` timeout, `ShopPolicy` + tool allowlist + post-output guard) | `CH-01`–`CH-08`, `PA-01`–`PA-10` |
| **2.8** | Orders & Payments (`P05` phone+warning, `P04` proof vs `Owner`/`Admin` verify, `P07` cancel-only) | `OS-01`–`OS-05`, `OS-10` |
| **2.9** | Full 46 M1 tests + v1 behavioral parity + MySQL 8.4 CI + Pint/Larastan + 6 Bangla/Banglish eval migration | Full green CI (MySQL 8.4 + SQLite + Pint + Larastan + Vite) |
| **2.10** | Final M2 Review Packet, Reviewer sign-off & Topu PR merge approval | Independent Reviewer approval + Topu sign-off |
