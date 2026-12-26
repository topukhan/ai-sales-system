# v1 Salvage Inventory (`archive/pre-rebuild-v1`)

- **Baseline tag:** `archive/pre-rebuild-v1` on commit `711f55e` (verified restorable via `git archive`)
- **Purpose:** Authoritative salvage map for M1 (domain & golden spec extraction) and M2/M3 (rebuild & retirement). During M0 and M1, `platform/` and legacy Python remain **read-only salvage sources**.

## 1. Existing Test Suite (164 PHPUnit Tests across 27 Files + 6 Python Evals)
Treat as behavioral specifications — **do not blindly copy implementation-coupled assertions** into the new architecture:

| Salvage Bucket | Source Files | Tests | Salvage Disposition |
|---|---|---:|---|
| **Conversation State Machine & Context** | `ConversationStateMachineTest` (19), `MessengerContextTest` (13), `CriticalContextTest` (12), `CatalogReplyTest` (6) | 50 | Extract into M1 golden specs: `BROWSING/ORDERING/CONFIRMING/HANDOFF`, UI payload priority, bare-ordinal guards, 30-min `ORDERING` expiry, cancel-resurrection prevention, bounded negotiation/waive, handoff pause. Redesign internal slot keys into typed slots. |
| **Messenger External Behavior** | `MessengerTokenValidationTest` (12), `MessengerAdapterTest` (8), `MessengerOrderCaptureTest` (7) | 27 | Preserve external invariants: raw-body HMAC verify, `mid` dedup, echo/receipt ignore, `debug_token` checks, 24h window, trilingual order capture. Redesign tests for queued webhook ingestion & `Shop -> Channel` hierarchy. |
| **Security, Isolation & Abuse** | `WidgetAbuseTest` (8), `TenancyIsolationTest` (7), `LoadAbuseTest` (5), `IndependentRetestTest` (5), `SecurityAuditTest` (4), `MerchantSecretsTest` (4), `P2HardeningTest` (3) | 36 | Carry forward every security invariant and expand for `Shop` isolation, RBAC (`owner`/`admin`/`staff`), and queued job tenant context. |
| **Orders, Pricing & Catalog** | `AvailabilityPricingTest` (8), `CatalogTest` (6), `OrderFlowTest` (5), `OrderLinkedInboxTest` (5) | 24 | Preserve server price authority (`bcmath`), normalized availability (`status` vs `count`), COD/zone/free-threshold snapshots, CSV import row-error reporting, ordered-product delete `409`, order-linked inbox timeline. |
| **Inbox & Website Widget** | `InboxTest` (7), `WidgetSliceTest` (6), `WidgetFetchTest` (3), `WidgetSetupTest` (3) | 19 | Preserve tenant-scoped inbox, unread cursor, widget origin canonicalization, cursor polling. Unify Website & Messenger under one sales pipeline. |
| **Auth, Legal & Boilerplate** | `PasswordResetTest` (4), `AuthPagesTest` (1), `LegalPagesTest` (1), `ExampleTest` (2) | 8 | Preserve non-enumerating auth/reset + session invalidation and legal pages; drop default `ExampleTest`s. |
| **Legacy Python Evals** | `eval/test-cases.json` | 6 | Migrate Bangla/Banglish price/out-of-stock/unknown/greeting-neutrality golden cases into Laravel golden eval suite in M2 before retiring Python. |

## 2. Database Schema Knowledge (17 Migrations, 12 Custom Tables)
- **Keep patterns:** Composite `(id, tenant_id)` foreign keys; separate monetary snapshot columns on `orders` (`subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `delivery_zone_name`, `payment_method`); `order_items.product_id` `restrictOnDelete()`; unique idempotency keys on `messages` and `orders`; `encrypted` casts + `$hidden` + raw-attribute `has*()` helpers for secrets.
- **Redesign in M1/M2:** Split overloaded `merchants` -> `tenants` + `shops` + `ai_provider_configs`; introduce unified `channels` (Website, Messenger, WhatsApp); separate `customers`, `channel_identities`, and `ad_attributions`; replace untyped `conversations.context_slots` JSON flags with structured state/slot persistence; add `webhook_events` table for async idempotent processing; drop redundant `orders.total` column; add composite tenant protection to order-linked timeline references.

## 3. Messenger Integration Quirks to Preserve (Replace Internal Implementation)
- PHP converts dot query params (`hub.mode` -> `hub_mode`, `hub.verify_token` -> `hub_verify_token`, `hub.challenge` -> `hub_challenge`).
- Verify `X-Hub-Signature-256` HMAC-SHA256 over **raw request bytes** (`$request->getContent()`) using `hash_equals` before JSON decoding.
- Support `appsecret_proof` HMAC on outbound Graph API calls when `app_secret` is configured.
- Validate page tokens via `GET /debug_token` (`is_valid`, `type === PAGE`, `app_id`, `profile_id === page_id`, `pages_messaging` scope); fallback `GET /me?fields=id` intentionally omits `name` because Graph v25 rejects `name` on page tokens with error 100.
- Safe Graph error logging: log HTTP status + numeric `code`/`subcode`/`type` only — never raw body or tokens.
- Fix v1 bugs during rebuild: move webhook & outbound sends to queued jobs, eliminate shared mutable `$replyOptions` bug, prefer OAuth/Meta Login for Business over manual token paste wherever supported, and support referrals/attachments.

## 4. Vue Frontend Assets (19 Files, 3,315 Lines)
- **Reuse UX patterns & visual design:** `docs/project/UI_DESIGN.md`, `resources/css/app.css`, mobile-first responsive layout (sidebar + bottom nav + sheet), order-linked inbox UX, CSV import template + row-error download UX, public Meta App Review legal Blade pages (`/privacy`, `/terms`, `/data-deletion`).
- **Decompose & upgrade screen-by-screen in M3+:** Break down `Inbox.vue` (1,054 lines), `Dashboard.vue` (748 lines), and `Orders.vue` (399 lines) into modular Vue 3 + strict TypeScript components with typed API clients, shop context switcher, RBAC visibility, and component tests.

## 5. Legacy Python Prototype (18 Files, 1,031 Lines)
- Files: `server.py`, `run_fake.py`, `adapters/`, `core/`, `layers/`, `providers/`, `ui/`, `eval/`, `contracts/`, `connectors/`, `examples/`, `skills/`.
- **Plan:** Preserve untouched during M0/M1 (referenced in `archive/pre-rebuild-v1`). In M2, after migrating the 6 golden cases from `eval/test-cases.json` into the Laravel golden suite and obtaining Topu's explicit approval, remove legacy Python prototype directories cleanly.
