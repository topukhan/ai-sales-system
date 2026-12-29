# M1 Phase A — Domain Model, State Transitions & Implementation Plan (Revised)

- **Milestone:** `M1 — Domain & Architecture Foundation` (**Phase A: Revised Design & Plan Review**)
- **Status:** Revised per Reviewer's `APPROVE WITH CHANGES` (D1–D3 locked, transition guards, concurrency/idempotency, tenant isolation, webhook safeguards, testable B1–B5 criteria). **Phase B is NOT authorized yet. Zero Laravel scaffolding, zero app code, zero UI changes, zero deployment.**
- **Locked Policy Baseline:** `P01–P08` + Locked Decisions `D1–D3` (2026-12-27)
- **Locked Architecture:** Modular monolith; `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Facebook Messenger, WhatsApp sharing one sales core); explicit server-side tenant isolation; provider-neutral AI layer; queued idempotent webhooks; `Catalog != Inventory != Product Sources != Orders`; `Customer Identity != Channel Identity != Ad Attribution`.

---


> **Amended 2026-12-28.** P02, P04, the unknown-info row in §3.1 and the approval and payment rows in §3.2 are changed by [BUSINESS_RULES.md](../product/BUSINESS_RULES.md), [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md) and [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md). Those documents win. This file is kept as the M1 record.

## 1. Locked Policy Baseline (`P01–P08`) & Locked Decisions (`D1–D3`)

| ID | Locked Rule | Enforced Domain Invariant |
|---|---|---|
| **P01** | Refund answered from merchant policy only, else handoff; AI never approves/promises refund. | `ShopPolicy.refund_policy_text` is the sole grounding source; missing/ambiguous policy or refund-approval request triggers `HUMAN` handoff. AI has zero refund-mutation tools. |
| **P02** | Unknown → `HUMAN`; admin controls `AI`/`HUMAN`; no AI reply in `HUMAN`. | Unknown catalog/zone/availability/policy transitions `handling_mode` to `HUMAN`. Only authenticated authorized member may toggle `AI ↔ HUMAN`. `HUMAN` blocks AI generation **and** triggers pre-send recheck abort. |
| **P03** | Handoff timeout merchant-configurable in minutes; one apology; no auto-return to `AI`; idempotent. | Each `AI -> HUMAN` transition creates a unique `HandoffEpisode` (`episode_id`, `started_at`, `timeout_at`, `apology_sent_at`). Scheduler sends **at most one** idempotent apology (`handoff_apology:{conversation_id}:{episode_id}`) if no human replied before `timeout_at`. **Never auto-returns to `AI`.** |
| **P04** | AI never verifies payment; screenshot ≠ verified; order stays `PENDING`; admin confirms payment; minimal config. | Payment claims/screenshots/trx IDs create `OrderPaymentSubmission(status=SUBMITTED)` only. `Order.status` stays `PENDING` and `advance_paid` stays unchanged until an authorized Owner/Admin marks payment `VERIFIED` (server updates `advance_paid`, `due_amount`, `cod_collectible` + audit). Minimal config only. |
| **P05** | Phone primary + conversation ID; normalize phone; tenant-scoped; duplicate = warning not rejection. | Tenant-scoped `Customer` uses `normalized_phone` (canonical E.164/BD format) alongside immutable `conversation_id`. Existing phone in same tenant sets non-blocking `duplicate_phone_warning=true` — never rejects orders and never auto-merges unverified channel identities. |
| **P06** | Merchant system authoritative if integrated, else ours; verified webhook; idempotent; stale-event protection. | `ProductSource` declares `EXTERNAL_API` vs `INTERNAL`. External sync uses verified webhook/secure API, server-resolved tenant/shop, DB dedup by `(tenant_id, source_id, external_event_id)`, and monotonic `source_version`/`occurred_at` guard so stale events never overwrite fresher data. |
| **P07** | Order never delete, cancel only. | Zero delete endpoints or cascade-deletes on `Order`. Only explicit transition to `CANCELLED` is allowed, retaining immutable audit history and clearing active conversation order slots. |
| **P08** | Scoped RBAC-ready; full RBAC deferred. | Scoped membership model + Policy enforcement on all endpoints now; fine-grained custom role/permission builder deferred. |
| **D1** | **Merchant site/DB authority & no M1 anonymization engine:** Merchant site/DB is merchant-owned; exact data comes via secure API with external system authoritative; if merchant has no website/external system ⇒ our DB is authoritative. **No anonymization engine in M1**; orders are cancel-only (P07). | Single normalized `Catalog`/`Availability` contract supports both `EXTERNAL_API` (merchant-owned exact data) and `INTERNAL` (our DB when no website). No PII anonymization subsystem designed/built in M1; P07 cancel-only holds unconditionally. |
| **D2** | **Scoped role tiers (P08):** `Owner` = full tenant; `Admin` = delegated tenant/shop management; `Staff` = assigned scope (`tenant`, `multi-shop`, or single `shop`). Full RBAC deferred. | `tenant_memberships(role: owner|admin|staff, scope_type: tenant|multi_shop|shop)` + `membership_shop_scopes(membership_id, tenant_id, shop_id)`. Policies enforce both role tier and assigned shop scope; Staff never mutates secrets, channel credentials, or tenant ownership. |
| **D3** | **First-release handoff visibility (no notification center):** Inbox handoff indicator + unanswered count + takeover status + timeout/apology status ONLY. | Inbox query exposes `handling_mode`, `unanswered_handoff_count`, active `takeover_status` (assigned member / waiting human), and active `HandoffEpisode` timeout/apology status (`pending|apology_sent|human_replied|disabled`). **No notification center** (no email/push/webhook alert system). |

---

## 2. Modular Monolith Boundaries (Shared Core vs Channel Adapters)

Dependency direction strictly points **inward**: `Http/Adapters -> Application -> Domain <- Infrastructure`.

```mermaid
flowchart LR
    subgraph Channels["Channel Adapters (Thin — No Sales Rules)"]
        W["Website Widget Adapter"]
        M["Messenger Adapter"]
        WA["WhatsApp Adapter"]
    end

    subgraph App["Application Layer (Use Cases & Orchestration)"]
        ING["Inbound Message & Webhook Ingestion (Queued, Idempotent)"]
        ORCH["Sales Conversation Orchestrator (Pre-Send Recheck)"]
        ORD_UC["Order & Payment Confirmation Use Cases"]
        SYNC_UC["External Secure API / Webhook Sync Use Case"]
        HAND_UC["Handoff & Timeout Apology Scheduler"]
    end

    subgraph Domain["Shared Sales Core (Domain — Zero SDK/HTTP Imports)"]
        TEN["Tenancy & Scoped Access (Owner/Admin/Staff + Shop Scope)"]
        CAT["Catalog, Availability & Pricing Policy (External or Internal)"]
        CUST["Customer Identity & Attribution (Separated)"]
        CONV["Conversation State Machine, Typed Slots & HandoffEpisode"]
        ORD["Order (Cancel-Only) & Payment Submission Lifecycle"]
    end

    subgraph Infra["Infrastructure Layer"]
        DB["MySQL 8.x (Composite Tenant FKs + Unique Dedup Keys)"]
        Q["Queues & Idempotent Webhook Store"]
        AI["Provider-Neutral AI Adapter (BYOK Encrypted)"]
        EXT["Outbound Meta Graph / WhatsApp / Widget Delivery"]
    end

    Channels --> ING
    ING --> ORCH
    ORCH --> Domain
    ORD_UC --> Domain
    SYNC_UC --> Domain
    HAND_UC --> Domain
    App --> Infra
```

### Module Ownership (Single Owner per Table/Invariant)
1. **Tenancy & Scoped Access (`Tenancy`):** `tenants`, `shops`, `users`, `tenant_memberships` (`role`: `owner|admin|staff`, `scope_type`: `tenant|multi_shop|shop`), `membership_shop_scopes` (`membership_id`, `tenant_id`, `shop_id` — D2/P08), `shop_policies` (`refund_policy_text` P01, `handoff_timeout_minutes` P03, minimal delivery/COD/advance config P04), `ai_provider_configs` (encrypted BYOK credentials).
2. **Channels (`Channels`):** `channels` (`tenant_id`, `shop_id`, `type`: `website|messenger|whatsapp`, `external_identifier`, `encrypted_credentials`, `config_json`, `status`), `webhook_events` (verification status, DB dedup key, processing status). **Zero sales/pricing/order logic inside adapters.**
3. **Catalog, Product Sources & Availability (`Catalog`):** `product_sources` (`authority_mode`: `internal|external_api`, encrypted API/webhook credentials, D1/P06), `products` (`shop_id`, `external_product_id`, `sku`, `name`, `description`, `price`, `is_active`), `product_variants` (sellable unit seam), `availability_records` (`source_type`: `status|count`, `status`: `in_stock|low_stock|out_of_stock`, `stock_count`, `last_source_version`, `last_source_occurred_at`, `synced_at`).
4. **Customers & Attribution (`Customers`):** `customers` (`tenant_id`, `normalized_phone`, `display_name`, P05), `channel_identities` (`tenant_id`, `shop_id`, `channel_id`, `external_user_id`, nullable `customer_id`, `link_status`: `unlinked|verified`), `identity_link_events`, `ad_attributions` (`tenant_id`, `shop_id`, `conversation_id`, `channel_type`, `source`, `campaign_id`, `ad_id`, `referral_payload` — strictly separate from `Customer` and `Order`).
5. **Conversations & Handoff (`Conversations`):** `conversations` (`tenant_id`, `shop_id`, `channel_id`, `channel_identity_id`, nullable `customer_id`, `inbox_status`, `handling_mode`: `ai|human`, `conversation_mode`: `browsing|ordering|confirming|handoff`, `assigned_user_id`, `last_read_message_id`, `last_customer_message_at`), `conversation_slots` (typed validated slots distinguishing `ai_inferred`, `customer_provided`, `merchant_verified`, `authoritative`), `handoff_episodes` (P02/P03/D3: `episode_id`, `reason`, `triggered_by`, `started_at`, `timeout_at`, `first_human_reply_at`, `apology_sent_at`, `resolved_at`), `messages` (`role`: `customer|assistant|merchant|system`, `channel_message_id`, `client_message_id`, `delivery_status`, `order_id`, `metadata`).
6. **Orders & Payments (`Orders`):** `orders` (`tenant_id`, `shop_id`, `conversation_id`, nullable `customer_id`, `idempotency_key`, `status`: `pending|confirmed|cancelled` — P07 cancel only, `payment_status`: `not_required|awaiting_payment|proof_submitted|verified`, `subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `cod_collectible`, `delivery_zone_name`, `payment_method`, `customer_name`, `normalized_phone`, `delivery_address`, `duplicate_phone_warning`, `customer_confirmed_at`, `cancelled_at`, `cancelled_by_type`, `cancellation_reason`), `order_items` (snapshot, `restrictOnDelete()`), `order_payment_submissions` (P04: `method`, `reference`, `attachment_path`, `status`: `submitted|verified|rejected`, `verified_by_user_id`, `verified_at`), `delivery_zones`.
7. **Audit & Observability (`Audit`):** `audit_logs` (`tenant_id`, `shop_id`, `actor_type`, `actor_id`, `event`, `subject_type`, `subject_id`, sanitized `metadata` — zero secrets).

---

## 3. Explicit State Transitions, Guards & Rejection Rules

**Universal Transition Invariant:** Every state machine uses an explicit allowlist transition matrix enforced inside a database transaction (`lockForUpdate`). **Any transition not in the allowlist is explicitly rejected** (`DomainTransitionException` -> HTTP `422` for API/UI actions or terminal rejection/audit for async events) — never silently ignored or coerced.

### 3.1 Conversation Handling, Mode & Handoff Timeout (`P01`, `P02`, `P03`, `D3`)
Orthogonal states:
- `handling_mode`: `AI` | `HUMAN`
- `conversation_mode`: `BROWSING` | `ORDERING` | `CONFIRMING` | `HANDOFF`
- `inbox_status`: `OPEN` | `WAITING_CUSTOMER` | `WAITING_MERCHANT` | `CLOSED`

| Current State | Trigger / Event | Explicit Guard | Next State | Atomic Side Effects & Invalid-Transition Rule |
|---|---|---|---|---|
| `AI / BROWSING` | Explicit buy/order intent or UI order action | `inbox_status != CLOSED` AND shop/product active | `AI / ORDERING` | Open typed order draft; ask only missing slots |
| `AI / ORDERING` | Greeting/catalog browse OR idle ≥ 30 min | `handling_mode == AI` | `AI / BROWSING` | Clear pending confirm; preserve non-cancelled slots |
| `AI / ORDERING` | All required slots valid + customer confirms summary | Server revalidates availability (D1/P06) & pricing; `handling_mode == AI` | `AI / BROWSING` | Create `Order(PENDING)` + snapshot + timeline event; P05 duplicate phone sets warning only |
| `AI / *` | Customer asks to cancel active order | Active `PENDING` order exists; `handling_mode == AI` | `AI / CONFIRMING` | Store typed `PendingCancelAction` (30-min expiry) |
| `AI / CONFIRMING` | Explicit "yes" before expiry | `PendingCancelAction` unexpired & matches active `PENDING` order | `AI / BROWSING` | Transition order `PENDING -> CANCELLED` (P07), clear slots, set slot boundary |
| `AI / *` | Unknown info / stale stock / missing refund policy / refund approval request / human request (`P01`, `P02`) | `inbox_status != CLOSED` | `HUMAN / HANDOFF` | `lockForUpdate` conversation; create `HandoffEpisode(timeout_at = now + handoff_timeout_minutes if configured)`; send 1 ack; set `WAITING_MERCHANT` |
| `HUMAN / HANDOFF` | New inbound customer message | `handling_mode == HUMAN` | `HUMAN / HANDOFF` | Persist message only — **AI BLOCKED: zero AI call, zero AI reply (P02)** |
| `HUMAN / HANDOFF` | Async AI reply job finishes after takeover (**Pre-send Recheck Safeguard**) | Re-read `conversation` with `lockForUpdate`: `handling_mode != AI` OR `inbox_status == CLOSED` | Unchanged | **ABORT send**, mark reply `SKIPPED_HUMAN_TAKEOVER` / `SKIPPED_CLOSED`, emit zero outbound channel message, audit event |
| `HUMAN / HANDOFF` | Handoff timeout job fires (`P03`) | `lockForUpdate` episode + conversation: `handling_mode == HUMAN` AND `apology_sent_at IS NULL` AND `first_human_reply_at IS NULL` AND `resolved_at IS NULL` AND `now >= timeout_at` | `HUMAN / HANDOFF` | Insert unique message (`handoff_apology:{conv}:{ep}`), set `apology_sent_at=now`, send if channel window open (else `SKIPPED_WINDOW_EXPIRED`). **NEVER auto-return to `AI`.** |
| `HUMAN / HANDOFF` | Authorized merchant manual reply | `inbox_status != CLOSED`; scope verified (D2); valid 24h channel window | `HUMAN / HANDOFF` | Persist + dispatch via adapter; set `first_human_reply_at` (cancels pending apology); set `WAITING_CUSTOMER` |
| `HUMAN / HANDOFF` | Authorized admin toggles handling to `AI` (`P02`) | Authenticated member with scope permission (D2) | `AI / BROWSING` | Close active `HandoffEpisode(resolved_at=now)`; resume AI |
| `*/CLOSED` | Visitor/customer inbound message | Website: **REJECT `422`** (cannot reopen). Messenger/WhatsApp: open fresh conversation (`AI / BROWSING`) | Rejected / Fresh | Closed conversation is never silently reopened by customer; only authorized staff/admin may reopen `CLOSED -> OPEN` |
| Any invalid transition | e.g., auto-return `HUMAN -> AI` by system/timeout, reply on `CLOSED` | Guard fails | **REJECTED** | Throw `DomainTransitionException` (`422` / audited rejection); zero state mutation |

### 3.2 Order & Payment Verification State Machine (`P04`, `P07`)
- `order.status` allowlist: `PENDING -> CONFIRMED | CANCELLED`; `CONFIRMED -> CANCELLED` (admin exception with required reason + audit); `CANCELLED -> []` (**terminal**). **No `DELETE` transition exists (P07).**
- `order.payment_status` allowlist: `NOT_REQUIRED -> []`; `AWAITING_PAYMENT -> PROOF_SUBMITTED | VERIFIED`; `PROOF_SUBMITTED -> VERIFIED | AWAITING_PAYMENT`; `VERIFIED -> []` (**terminal**).

| Current `(order.status, payment_status)` | Trigger | Explicit Guard (`lockForUpdate`) | Next State | Invariant & Rejection Rule |
|---|---|---|---|---|
| `(none)` | Validated order capture / widget propose + confirm | Availability & pricing server-revalidated; P05 phone normalized; unique idempotency key | `(PENDING, NOT_REQUIRED)` or `(PENDING, AWAITING_PAYMENT)` | Amounts snapshotted via `bcmath`; duplicate phone sets `duplicate_phone_warning=true`, never rejects |
| `(PENDING, AWAITING_PAYMENT)` | Customer sends screenshot or trx ID (`P04`) | `order.status == PENDING` AND `payment_status in [AWAITING_PAYMENT, PROOF_SUBMITTED]` | `(PENDING, PROOF_SUBMITTED)` | Persist `OrderPaymentSubmission(SUBMITTED)`; **payment claim ≠ verified**; `advance_paid` remains unchanged; AI replies "pending merchant review" only |
| `(PENDING, AWAITING_PAYMENT \| PROOF_SUBMITTED)` | Owner/Admin verifies payment (`P04`, `D2`) | Actor is authorized Owner/Admin in shop scope; `order.status == PENDING`; `payment_status != VERIFIED` | `(PENDING, VERIFIED)` | Mark submission `VERIFIED`, atomically update `advance_paid`, `due_amount`, `cod_collectible`, record audit + timeline event (idempotent on duplicate click) |
| `(PENDING, PROOF_SUBMITTED)` | Owner/Admin rejects proof (`P04`, `D2`) | Actor is authorized Owner/Admin in shop scope; rejection reason provided | `(PENDING, AWAITING_PAYMENT)` | Mark submission `REJECTED`; order remains `PENDING` |
| `(PENDING, NOT_REQUIRED \| VERIFIED)` | Authorized member confirms order | `customer_confirmed_at IS NOT NULL` AND (`payment_status == NOT_REQUIRED` OR `payment_status == VERIFIED`) | `(CONFIRMED, *)` | Confirmed totals immutable thereafter; attempting to confirm while `AWAITING_PAYMENT` or `PROOF_SUBMITTED` is **REJECTED (`422`)** |
| `(PENDING, *)` or `(CONFIRMED, *)` | Customer confirmed cancel (`PENDING` only) OR Authorized admin cancel (`P07`) | Valid actor & transition; reason required for post-confirmation cancel | `(CANCELLED, *)` | Set `cancelled_at`, `cancelled_by_type`, `cancellation_reason`; clear conversation order slots + boundary |
| Any invalid transition | e.g., `CANCELLED -> CONFIRMED`, `CANCELLED -> PENDING`, AI calling `verifyPayment`, `DELETE order` | Guard fails | **REJECTED** | Throw `DomainTransitionException` / `AuthorizationException` (`403`/`405`/`422`); zero mutation |

### 3.3 Inbound Webhook & Outbound Delivery State Machine
- **Inbound `webhook_events.status`:** `RECEIVED -> QUEUED -> PROCESSING -> PROCESSED | FAILED_RETRYABLE | FAILED_PERMANENT | IGNORED_DUPLICATE | IGNORED_STALE`; `FAILED_RETRYABLE -> PROCESSING | FAILED_PERMANENT`. Terminal states (`PROCESSED`, `FAILED_PERMANENT`, `IGNORED_*`) reject further mutation.
- **Outbound `messages.delivery_status`:** `PENDING -> SENT | FAILED_RETRYABLE | SKIPPED_HUMAN_TAKEOVER | SKIPPED_CLOSED | SKIPPED_WINDOW_EXPIRED`; `FAILED_RETRYABLE -> SENT | FAILED_PERMANENT`.

### 3.4 External Catalog/Stock Sync State Machine (`D1`, `P06`)
- `authority_mode == INTERNAL` (no merchant website): Dashboard/CSV edits update `products` + `availability_records`; external sync webhooks are **REJECTED (`409`)**.
- `authority_mode == EXTERNAL_API` (merchant site/DB authoritative):
  - Verified webhook or secure API pull resolves `(tenant_id, shop_id, product_source_id)` server-side.
  - Inside `DB::transaction` + `lockForUpdate` on target `availability_records` / product mapping:
    - If `incoming_version <= last_source_version` (or when unversioned, `incoming_occurred_at <= last_source_occurred_at`): **STALE — DO NOT OVERWRITE**, acknowledge `200`, record `webhook_events.status = IGNORED_STALE` + `audit_logs(sync.stale_ignored)`.
    - If newer: apply exact external price/stock/status atomically, update `last_source_version` & `synced_at`.
  - Manual dashboard overwrites of externally owned stock counts are **REJECTED (`422`)** (displayed read-only with sync timestamp).

---

## 4. Concurrency, Idempotency, Tenant Isolation & Webhook Safeguards

### 4.1 Concurrency & Idempotency Controls
- **Inbound message dedup:** DB unique `(tenant_id, channel_id, channel_message_id)` (Messenger `mid`, WhatsApp `wamid`) and `(conversation_id, client_message_id)` (Website). Duplicate insert catches `UniqueConstraintViolation` and returns existing record with zero second job/AI call.
- **Pre-send recheck (`AI -> HUMAN` race):** Async AI worker runs outside DB lock while calling LLM, then acquires `lockForUpdate` on `conversations` immediately before persisting/dispatching the reply. If `handling_mode !== AI` or `inbox_status === CLOSED` or a newer merchant reply exists, abort send (`SKIPPED_HUMAN_TAKEOVER` / `SKIPPED_CLOSED`).
- **Handoff timeout idempotency (`P03`):** `handoff_episodes` locked with `lockForUpdate`; apology message uses unique `client_message_id = handoff_apology:{conversation_id}:{episode_id}`; retries/concurrent schedulers produce at most 1 apology and never toggle `handling_mode`.
- **Order & payment concurrency (`P04`, `P07`):** Unique `(tenant_id, shop_id, conversation_id, idempotency_key)` on `orders`; all order/payment state changes run inside `DB::transaction` with `lockForUpdate`.
- **External sync concurrency (`P06`):** Unique `(tenant_id, product_source_id, external_event_id)` on `webhook_events` + `lockForUpdate` + monotonic version/timestamp check on `availability_records`.

### 4.2 Explicit Tenant & Scope Isolation Controls (`D2`, `P08`)
- **Zero hidden global magic:** Explicit `TenantContext` + `ShopContext` value objects populated by verified auth middleware (for dashboard) or verified channel/source lookup (for webhooks/widget) — fail-closed if unresolved.
- **Scoped access enforcement (D2):**
  - `Owner`: all shops & tenant settings (secrets, channels, team, policies, pricing, payment verification, orders, inbox).
  - `Admin`: delegated tenant/shop management & payment verification (cannot transfer/delete tenant ownership).
  - `Staff`: strictly restricted to assigned scope (`tenant` / `multi_shop` / single `shop` via `membership_shop_scopes`) for inbox, handoff takeover, and order confirm/cancel — **denied (`403`)** on secrets, channel credentials, pricing/policy config, and out-of-scope shops (`404` no existence leak).
- **Database defense in depth:** Composite `(id, tenant_id)` FKs on child tables (`shops`, `channels`, `conversations`, `messages`, `orders`, `order_items`, `handoff_episodes`, `order_payment_submissions`).
- **Queue tenant safety:** Every job serializes immutable `TenantContext` DTO (`tenant_id`, `shop_id`), re-validates entity ownership in worker middleware, and clears context in `finally`.

### 4.3 Webhook Security Safeguards (Messenger, WhatsApp, External Merchant API)
1. **Raw-body signature verification first:** Verify HMAC-SHA256 (`X-Hub-Signature-256` for Meta/WhatsApp; per-source HMAC header for external merchant sync) over raw `$request->getContent()` using constant-time `hash_equals` **before** JSON parsing; invalid/missing → `403` with zero writes.
2. **Server-side tenant/shop binding:** Resolve tenant/shop solely from verified `page_id` / `phone_number_id` / `product_source_id`. Client-supplied `tenant_id`/`shop_id` in payload is ignored. Unknown/inactive source → `200` drop + sanitized audit event (no payload dump).
3. **Bounded ingestion:** Enforce payload size cap, per-IP + per-channel/source rate limits, fast `200` ack after transactional `webhook_events` insert + queue dispatch (never run LLM or outbound Graph sends inside webhook HTTP request).
4. **Secret hygiene:** Encrypted credentials at rest (`encrypted` cast, `$hidden`, write-only API); zero tokens/keys/raw Graph bodies in logs, exceptions, or audit metadata.

### 4.4 Mandatory Safeguards Checklist (All 7 Locked)
1. **`HUMAN` blocks AI:** Inbound messages in `HUMAN` mode never invoke AI or send AI replies.
2. **Recheck before send:** Async AI worker re-checks `handling_mode == AI` and `inbox_status != CLOSED` under lock right before sending.
3. **Timeout no auto-AI:** P03 timeout sends at most one idempotent apology and never auto-returns conversation to `AI`.
4. **Payment claim ≠ verified:** Customer screenshot/trx text records `SUBMITTED` only; order stays `PENDING` until Owner/Admin verifies.
5. **Idempotent webhooks:** DB unique keys prevent duplicate messages, AI replies, orders, or sync updates under retries.
6. **Stale event no overwrite:** Monotonic `source_version` / `occurred_at` guard rejects older external sync payloads without overwriting fresher state.
7. **Invalid transition reject:** Explicit transition allowlists reject every disallowed status/handling/payment transition atomically (`422` / audited rejection).

---

## 5. Staged M1 Phase B Plan & Testable Exit Criteria (NOT Authorized Yet)

> **Scope discipline:** M1 produces **domain & architecture design artifacts ONLY** (zero Laravel scaffolding, zero migrations, zero app code, zero UI edits). **Phase B does NOT start until Reviewer approves this revised Phase A packet and Topu authorizes Phase B.**

| Batch | Planned Deliverables (Phase B) | Target Files | Testable Exit Criteria (Verifiable Checks for Reviewer) |
|---|---|---|---|
| **B1 — Tenancy, Hierarchy & Scoped Access ADR** | `ADR 0006`: `Tenant -> Shop -> Channel` schema ownership, fail-closed `TenantContext`/`ShopContext`, composite FKs, D2/P08 `Owner`/`Admin`/`Staff` (`tenant`/`multi_shop`/`shop`) policy matrix, queue tenant-context contract | 2–3 files | (1) Every tenant-owned table specifies composite `(id, tenant_id)` FK + owning module; (2) explicit Role × Scope × Action matrix has zero ambiguous cells and blocks Staff from secrets/channels/out-of-scope shops; (3) worker context reset & cross-tenant `404` rules defined with negative test cases; (4) `validate.py` + `test_validator.py` pass. |
| **B2 — Customer Identity, Attribution, Orders & Sync ADRs** | `ADR 0007` (P05 normalized phone primary + conversation ID + duplicate=warning + separated `ChannelIdentity` & `AdAttribution`); `ADR 0008` (P04 payment proof vs admin verify, P07 cancel-only, D1/P06 external API authoritative vs internal DB + monotonic stale-event guard, no M1 anonymization engine) | 3 files | (1) Zero auto-merge paths on weak identifiers; duplicate phone explicitly maps to non-blocking warning; (2) order & payment allowlist matrices enumerate every valid AND invalid transition with exact rejection behavior; (3) external sync contract specifies HMAC verify, DB dedup key, and `version <= last_version` stale-drop proof; (4) `validate.py` passes. |
| **B3 — Provider-Neutral AI, Typed Slots & Handoff ADR** | `ADR 0009`: AI contract boundaries, typed slot schema (`ai_inferred`/`customer_provided`/`merchant_verified`/`authoritative`), P01 refund grounding/handoff, P02/P03 `HandoffEpisode` + pre-send recheck + D3 inbox visibility fields, and **M1 architectural validation of `laravel/ai` vs custom adapter** + **Vue Router vs Inertia** evaluation | 2–3 files | (1) Domain layer has zero imports of external AI SDKs or channel SDKs; (2) `HUMAN` block + pre-send recheck race sequence + P03 idempotent single-apology lock are fully specified; (3) `laravel/ai` and frontend routing evaluations explicitly state Accept/Reject/Defer criteria for M2 with alternatives and risks; (4) `validate.py` passes. |
| **B4 — Critical Flows & Golden Behavioral Test Specs** | `docs/architecture/CRITICAL_FLOWS.md` (Website, Messenger, WhatsApp end-to-end sequences + queued webhook/retry + D1/P06 sync + P03 timeout + P04 payment proof) and `docs/engineering/GOLDEN_TEST_SPECS.md` (migrated v1 invariants + P01–P08 + D1–D3 + all 7 mandatory safeguards) | 2–3 files | (1) All 3 channels trace through the exact same `SalesConversationOrchestrator` & `OrderService` with zero adapter-level business rules; (2) every one of the 7 mandatory safeguards (`HUMAN` blocks AI, pre-send recheck, timeout no auto-AI, payment claim≠verified, idempotent webhook, stale event no overwrite, invalid transition reject) has ≥ 1 concrete Given/When/Then golden test case with deterministic assertions (no brittle AI wording); (3) all 164 v1 test buckets accounted for; (4) `validate.py` passes. |
| **B5 — M1 Verification & Exit Review Packet** | Update `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `docs/project/HANDOFF.md`, `docs/decisions/README.md`; run full local + CI verification; submit for independent Reviewer M1 sign-off & Topu M1 exit approval | 3–4 files | (1) All M1 acceptance criteria (§7) traceable to exact files; (2) `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6), and both GitHub Actions workflows (`engineering-os`, `ci`) pass green; (3) zero app/UI/production modifications verified via `git diff main --stat`; (4) independent Reviewer approval + Topu M1 sign-off recorded before M2. |

---

## 6. Prioritized M1 Architecture & Domain Risks (Synced with `docs/project/RISKS.md`)

| Priority | Risk | Concrete Failure Mode | Required Safeguard / Mitigation |
|---|---|---|---|
| **P0** | Cross-tenant or out-of-scope shop data leak | Omitted `tenant_id`/`shop_id` filter, Staff querying unassigned shop, or worker inheriting prior job context | Fail-closed `TenantContext`/`ShopContext`, composite `(id, tenant_id)` FKs, D2 scoped Policies (`404` cross-tenant/out-of-scope), mandatory worker context validation + `finally` reset |
| **P0** | AI policy violation on refund (P01), `HUMAN` mode (P02), or payment (P04) | AI approves refund, sends reply after admin takeover, or confirms order from fake screenshot | Zero AI refund/payment tools; `HUMAN` blocks AI + **pre-send lock recheck** aborts in-flight AI replies; payment claim creates `SUBMITTED` only, order stays `PENDING` |
| **P0** | Unverified or spoofed webhook mutates conversations or external stock | Forged `POST` payload or forged `tenant_id` alters stock/orders | Raw-body HMAC `hash_equals` before JSON parse (`403` on failure), server-only tenant/shop mapping, rate limits, payload caps |
| **P1** | Handoff timeout race sends duplicate apologies or auto-returns to AI (P03) | Concurrent cron/worker jobs fire twice or reply arrives during timeout job | `lockForUpdate` on `HandoffEpisode`, unique key `handoff_apology:{conv}:{ep}`, skip if `first_human_reply_at` set, zero code path auto-returns `HUMAN -> AI` |
| **P1** | Stale external sync webhook overwrites newer merchant stock/price (D1/P06) | Out-of-order delayed webhook arrives after newer update | `lockForUpdate` + monotonic `source_version` / `occurred_at` guard; older/equal events ignored & audited (`sync.stale_ignored`) |
| **P1** | Invalid state transition corrupts order/payment/conversation lifecycle | Re-confirming cancelled order, confirming unpaid advance order, deleting order (P07), reopening closed widget chat | Explicit allowlist transition guards inside `DB::transaction` + `lockForUpdate`; invalid transitions rejected (`422`); zero `DELETE` path on orders |
| **P1** | Duplicate phone causes silent customer merge or blocks valid order (P05) | Two family/shared-phone buyers merged or second order rejected | Tenant-scoped `normalized_phone` lookup emits non-blocking `duplicate_phone_warning` only; unverified channel identities never auto-merged |
| **P1** | Channel adapter divergence (Website vs Messenger vs WhatsApp) | One channel skips order capture, pricing authority, or handoff guards | All 3 thin adapters invoke one shared `SalesConversationOrchestrator` & `OrderService` |

---

## 7. M1 Overall Acceptance Criteria (Verifiable Gate Before M2)

1. Revised Phase A (`M1_PHASE_A_DESIGN.md`, `BUSINESS_RULES.md`, `RISKS.md`, `REVIEW_PACKET.md`) approved by Reviewer, and Phase B explicitly authorized.
2. All 8 locked policies (`P01–P08`) and all 3 locked decisions (`D1–D3`) are consistently reflected with zero contradictions and zero invented rules.
3. All 7 mandatory safeguards (`HUMAN` blocks AI, recheck before send, timeout no auto-AI, payment claim≠verified, idempotent webhook, stale event no overwrite, invalid transition reject) are codified in ADRs, flows, and golden test specs.
4. Phase B batches B1–B5 satisfy every testable exit criterion in §5, including M1 architectural validation of `laravel/ai` and frontend routing before any M2 commitment.
5. `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`, and both GitHub Actions CI workflows (`engineering-os.yml`, `ci.yml`) pass green with zero app/UI/production changes.
6. Independent Reviewer approves final M1 `REVIEW_PACKET.md` and Topu grants explicit M1 sign-off before M2 starts.
