# M1 Phase A — Domain Model, State Transitions & Implementation Plan

- **Milestone:** `M1 — Domain & Architecture Foundation` (**Phase A: Design & Plan Review**)
- **Status:** Proposed for **Reviewer** architecture review and **Topu** approval of remaining open decisions. **No broad M1 Phase B work, no Laravel scaffolding, no app code, no UI changes, no deployment.**
- **Locked Policy Baseline:** `P01–P08` (approved 2026-12-27)
- **Locked Architecture:** Modular monolith; `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Facebook Messenger, WhatsApp sharing one sales core); explicit server-side tenant isolation; provider-neutral AI layer; queued idempotent webhooks; `Catalog != Inventory != Product Sources != Orders`; `Customer Identity != Channel Identity != Ad Attribution`.

---

## 1. Locked Policy Baseline (`P01–P08`) Mapped to Domain Invariants

| Policy | Locked Rule | Enforced Domain Invariant |
|---|---|---|
| **P01** | Refund answered from merchant policy only, else handoff; AI never approves/promises refund. | `ShopPolicy.refund_policy_text` is sole grounding source; missing policy or refund-approval request triggers `HUMAN` handoff. AI has zero refund-mutation tools. |
| **P02** | Unknown → `HUMAN`; admin controls `AI`/`HUMAN`; no AI reply in `HUMAN`. | Any unknown catalog/zone/availability/policy state transitions `handling_mode` to `HUMAN`. Only authenticated admin/staff action may toggle `AI ↔ HUMAN`. Inbound pipeline short-circuits AI generation whenever `handling_mode = HUMAN`. |
| **P03** | Handoff timeout merchant-configurable in minutes; one apology; no auto-return to `AI`; idempotent. | Each `AI -> HUMAN` transition creates a unique `HandoffEpisode` (`episode_id`, `started_at`, `timeout_at`, `apology_sent_at`). Scheduler/job sends **at most one** apology per episode (unique key `handoff_apology:{conversation_id}:{episode_id}`) if no merchant reply occurred before `timeout_at`. `handling_mode` stays `HUMAN` permanently until admin toggles back. |
| **P04** | AI never verifies payment; screenshot ≠ verified; order stays `PENDING`; admin confirms payment; minimal config. | Customer payment proof (screenshot/trx ID) creates `OrderPaymentSubmission(status=SUBMITTED)` only. `Order.status` stays `PENDING`, `advance_paid` stays `0.00` until an admin explicitly marks payment `VERIFIED` (server recomputes `due_amount`/`cod_collectible` + audit log). |
| **P05** | Phone primary + conversation ID; normalize phone; tenant-scoped; duplicate = warning not rejection. | `Customer` is tenant-scoped with `normalized_phone` (primary lookup key, canonical E.164/BD format) while `Conversation` keeps its own immutable `conversation_id`. Matching an existing phone in the same tenant records a non-blocking `duplicate_phone_warning` flag/event — never rejects an order and never auto-merges unverified channel identities. |
| **P06** | Merchant system authoritative if integrated, else ours; verified webhook; idempotent; stale-event protection. | Each `Shop` / `ProductSource` declares authority mode (`INTERNAL` vs `EXTERNAL_WEBHOOK`). External sync webhooks verify raw-body HMAC/secret, resolve tenant/shop server-side, deduplicate by `(tenant_id, source_id, external_event_id)`, and drop/audit out-of-order events where `source_version <= last_applied_version` (or `occurred_at < last_applied_at`). |
| **P07** | Order never delete, cancel only. | No hard-delete or soft-delete endpoint on `Order`. Only valid transition to `CANCELLED` is allowed, preserving immutable audit history and clearing active conversation order slots. |
| **P08** | Scoped RBAC-ready; full RBAC deferred. | `TenantMembership` stores `role` (`owner`/`admin`/`staff`) plus optional `shop_id` scope seam (`tenant_membership_shops` ready) enforced via Laravel Policies (`owner`/`admin` manage secrets/channels/policies/payment confirmation; `staff` handles inbox/orders). Fine-grained custom role builder is deferred. |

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
        ORCH["Sales Conversation Orchestrator"]
        ORD_UC["Order & Payment Confirmation Use Cases"]
        SYNC_UC["External Catalog/Stock Sync Use Case"]
        HAND_UC["Handoff & Timeout Apology Scheduler"]
    end

    subgraph Domain["Shared Sales Core (Domain — Zero SDK/HTTP Imports)"]
        TEN["Tenancy & Scoped Auth (Tenant -> Shop -> Channel)"]
        CAT["Catalog, Availability & Pricing Policy"]
        CUST["Customer Identity & Attribution (Separated)"]
        CONV["Conversation State Machine & Typed Slots"]
        ORD["Order, Payment Proof & Immutable Lifecycle"]
    end

    subgraph Infra["Infrastructure Layer"]
        DB["MySQL 8.x (Composite Tenant FKs)"]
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
1. **Tenancy & Access (`Tenancy`):** `tenants`, `shops`, `users`, `tenant_memberships`, `membership_shop_scopes` (RBAC-ready seam, P08), `shop_policies` (refund policy P01, handoff timeout minutes P03, delivery/COD/advance minimal config P04), `ai_provider_configs` (encrypted BYOK credentials, multi-provider ready).
2. **Channels (`Channels`):** `channels` (`id`, `tenant_id`, `shop_id`, `type`: `website|messenger|whatsapp`, `external_identifier`, `encrypted_credentials`, `config_json`, `status`), `webhook_events` (raw verification status, dedup key, processing status). **Zero sales/pricing logic inside adapters.**
3. **Catalog, Product Sources & Availability (`Catalog`):** `product_sources` (`authority_mode`: `internal|external`, encrypted webhook secret, P06), `products` (`shop_id`, `sku`, `name`, `description`, `price`, `is_active`), `product_variants` (sellable unit seam), `availability_records` (`source_type`: `status|count`, `status`: `in_stock|low_stock|out_of_stock`, `stock_count`, `last_source_version`, `last_source_occurred_at`, `synced_at`).
4. **Customers & Attribution (`Customers`):** `customers` (`tenant_id`, `normalized_phone`, `display_name`, P05), `channel_identities` (`tenant_id`, `shop_id`, `channel_id`, `external_user_id`, nullable `customer_id`, `link_status`: `unlinked|verified`), `identity_link_events`, `ad_attributions` (`tenant_id`, `shop_id`, `conversation_id`, `channel_type`, `source`, `campaign_id`, `ad_id`, `referral_payload` — strictly separate from `Customer` and `Order`).
5. **Conversations & Handoff (`Conversations`):** `conversations` (`tenant_id`, `shop_id`, `channel_id`, `channel_identity_id`, nullable `customer_id`, `status`, `handling_mode`: `ai|human`, `conversation_mode`: `browsing|ordering|confirming|handoff`, `assigned_user_id`, `last_read_message_id`, `last_customer_message_at`), `conversation_slots` (typed validated slots distinguishing `ai_inferred`, `customer_provided`, `merchant_verified`, `authoritative`), `handoff_episodes` (P02/P03: `episode_id`, `reason`, `triggered_by`, `timeout_at`, `apology_sent_at`, `resolved_at`), `messages` (`role`: `customer|assistant|merchant|system`, `channel_message_id`, `client_message_id`, `delivery_status`, `order_id`, `metadata`).
6. **Orders & Payments (`Orders`):** `orders` (`tenant_id`, `shop_id`, `conversation_id`, nullable `customer_id`, `idempotency_key`, `status`: `pending|confirmed|cancelled` — P07 never deleted, `payment_status`: `not_required|awaiting_payment|proof_submitted|verified`, `subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `cod_collectible`, `delivery_zone_name`, `payment_method`, `customer_name`, `normalized_phone`, `delivery_address`, `duplicate_phone_warning`, `customer_confirmed_at`, `cancelled_at`, `cancellation_reason`), `order_items` (price/name/variant snapshot, `restrictOnDelete()`), `order_payment_submissions` (P04: `method`, `reference`, `attachment_path`, `status`: `submitted|verified|rejected`, `verified_by_user_id`, `verified_at`), `delivery_zones`.
7. **Audit & Observability (`Audit`):** `audit_logs` (`tenant_id`, `shop_id`, `actor_type`, `actor_id`, `event`, `subject_type`, `subject_id`, sanitized `metadata` — zero secrets).

### Explicit Tenant Isolation Contract (Defense in Depth)
- Every tenant-owned table carries `tenant_id` (and `shop_id` for shop-scoped entities) with **composite `(id, tenant_id)` foreign keys** across parent/child links (`shops`, `channels`, `conversations`, `messages`, `orders`, `order_items`, `handoff_episodes`, `order_payment_submissions`).
- HTTP/Dashboard requests resolve `TenantContext` + `ShopContext` strictly from authenticated session membership (`TenantMembership`), fail-closed (no implicit fallback to `first()` without explicit verified context).
- Public widget & external webhooks resolve `(tenant_id, shop_id, channel_id)` strictly from verified server-side mapping (`widget.public_id`, Meta `page_id`, WhatsApp `phone_number_id`, `product_source_id`). Client-supplied `tenant_id` is ignored.
- Every queued job carries immutable `TenantContext` DTO, re-validates ownership inside the worker, and clears context in `finally` so consecutive jobs never leak tenant state.
- Cross-tenant resource lookups return **`404`** (no existence leak).

---

## 3. Explicit State Transitions

### 3.1 Conversation Handling & Mode State Machine (`P01`, `P02`, `P03`)
Two orthogonal, explicit states prevent v1's tangled flags:
- **`handling_mode` (Authority):** `AI` | `HUMAN`
- **`conversation_mode` (Workflow):** `BROWSING` | `ORDERING` | `CONFIRMING` | `HANDOFF`
- **`inbox_status` (Queue state):** `OPEN` | `WAITING_CUSTOMER` | `WAITING_MERCHANT` | `CLOSED`

| Current State | Trigger / Event | Guard | Next State | Side Effects |
|---|---|---|---|---|
| `AI / BROWSING` | Explicit buy/order intent or UI order action | Product/shop active | `AI / ORDERING` | Initialize typed order draft; ask only missing slots |
| `AI / ORDERING` | Customer asks greeting/catalog/browse or idle ≥ 30 min | — | `AI / BROWSING` | Clear pending confirmation; keep non-cancelled slots |
| `AI / ORDERING` | All required slots valid + customer confirms summary | Server revalidates availability & pricing | `AI / BROWSING` | Create `Order(PENDING)` + snapshot + timeline event; P05 duplicate phone sets warning only |
| `AI / *` | Customer asks to cancel active order | Active `PENDING` order exists | `AI / CONFIRMING` | Store typed `PendingCancelAction` (30-min expiry) |
| `AI / CONFIRMING` | Explicit "yes" before expiry | `PendingCancelAction` valid | `AI / BROWSING` | Cancel order (P07), clear order slots, set slot boundary |
| `AI / *` | Unknown info / stale stock / missing refund policy / refund approval request / human request (`P01`, `P02`) | — | `HUMAN / HANDOFF` | Create `HandoffEpisode(timeout_at = now + handoff_timeout_minutes)`; send 1 handoff ack; set `WAITING_MERCHANT` |
| `HUMAN / HANDOFF` | New inbound customer message | `handling_mode == HUMAN` | `HUMAN / HANDOFF` | Persist message only — **ZERO AI call, ZERO AI reply (P02)** |
| `HUMAN / HANDOFF` | Timeout job fires (`now >= timeout_at`) (`P03`) | `apology_sent_at IS NULL` AND no merchant reply since `started_at` AND channel window valid | `HUMAN / HANDOFF` | Send **exactly 1** idempotent apology (`handoff_apology:{conv}:{ep}`); set `apology_sent_at`; **NO auto-return to `AI`** |
| `HUMAN / HANDOFF` | Merchant manual reply | Valid channel window | `HUMAN / HANDOFF` | Send via channel adapter; mark episode `first_human_reply_at`; cancel pending timeout apology |
| `HUMAN / HANDOFF` | Admin explicitly switches handling to `AI` (`P02`) | Authenticated authorized member | `AI / BROWSING` | Close active `HandoffEpisode(resolved_at=now)`; resume AI |
| `*/CLOSED` | Customer sends new message | Channel = Website: reject `422`. Channel = Messenger/WhatsApp: open fresh conversation | Fresh `AI / BROWSING` | Closed conversation never silently reopened by customer |

### 3.2 Order & Payment Verification State Machine (`P04`, `P07`)
- **`order.status`:** `PENDING` → `CONFIRMED` | `CANCELLED` (terminal; **NO `DELETED` state — P07**)
- **`order.payment_status`:** `NOT_REQUIRED` | `AWAITING_PAYMENT` → `PROOF_SUBMITTED` → `VERIFIED` (or `PROOF_SUBMITTED` → `AWAITING_PAYMENT` on admin rejection)

| Current `(order.status, payment_status)` | Trigger | Guard | Next State | Invariant |
|---|---|---|---|---|
| `(none)` | Validated order capture / widget propose + confirm | Availability & pricing server-revalidated; P05 phone normalized | `(PENDING, NOT_REQUIRED)` if no advance required, else `(PENDING, AWAITING_PAYMENT)` | Amounts snapshotted via `bcmath`; duplicate phone sets `duplicate_phone_warning=true`, never rejects |
| `(PENDING, AWAITING_PAYMENT)` | Customer sends screenshot or transaction reference | Any channel | `(PENDING, PROOF_SUBMITTED)` | Record `OrderPaymentSubmission(SUBMITTED)`; **AI NEVER marks verified (P04)**; notify admin in inbox |
| `(PENDING, PROOF_SUBMITTED)` | Admin verifies payment in dashboard (`P04`) | Authorized `owner`/`admin`; `lockForUpdate` | `(PENDING, VERIFIED)` | Update `advance_paid`, `due_amount`, `cod_collectible`; audit + timeline event |
| `(PENDING, PROOF_SUBMITTED)` | Admin rejects invalid proof (`P04`) | Authorized `owner`/`admin` | `(PENDING, AWAITING_PAYMENT)` | Mark submission `REJECTED` with reason; order stays `PENDING` |
| `(PENDING, NOT_REQUIRED \| VERIFIED)` | Admin confirms order | `customer_confirmed_at IS NOT NULL` AND (no advance required OR `payment_status == VERIFIED`) | `(CONFIRMED, *)` | Confirmed totals immutable thereafter |
| `(PENDING, *)` | Customer confirmed cancel OR Admin cancels (`P07`) | `lockForUpdate` | `(CANCELLED, *)` | Record `cancelled_at`, actor, reason; clear conversation order slots + boundary |
| `(CONFIRMED, *)` | Admin post-confirmation cancel (exception) | Explicit reason + audit | `(CANCELLED, *)` | Never deleted (P07); financial/audit record preserved |

### 3.3 Inbound Webhook & Outbound Delivery Lifecycle
- **Inbound `webhook_events.status`:** `RECEIVED` (signature verified & persisted with unique dedup key) → `QUEUED` → `PROCESSING` → `PROCESSED` | `FAILED_RETRYABLE` (exponential backoff) | `FAILED_PERMANENT` (dead-letter + inbox/admin visibility) | `IGNORED_DUPLICATE` / `IGNORED_STALE`.
- **Outbound `messages.delivery_status`:** `PENDING` → `SENT` (stores `channel_message_id`) | `FAILED_RETRYABLE` → `FAILED_PERMANENT` | `SKIPPED_WINDOW_EXPIRED` (Messenger/WhatsApp >24h window).

### 3.4 External Catalog/Stock Sync Lifecycle (`P06`)
- `authority_mode == INTERNAL`: Dashboard/CSV edits update `products` + `availability_records` directly; external sync webhooks rejected (`409`/`422`).
- `authority_mode == EXTERNAL`: Verified webhook updates mapped product/variant price & availability **only if** `(incoming_version > last_source_version)` (or monotonic timestamp when version absent); older/equal events are acknowledged `200` and recorded as `IGNORED_STALE`. Manual dashboard overwrites of synced counts are blocked (read-only with sync timestamp).

---

## 4. M1 Implementation Plan (Staged — Phase B After Reviewer & Topu Approval)

> **Scope discipline:** M1 produces **domain & architecture design artifacts ONLY** (ADRs, diagrams, contracts, critical flow specs, golden test specifications). **Zero Laravel scaffolding, zero migrations, zero app code, zero UI edits in M1** — all code implementation starts in **M2** after M1 sign-off.

| Batch | Planned Deliverables (M1 Phase B — Blocked Until Phase A Approval) | Target Files | Risk |
|---|---|---|---|
| **Phase B1 — Policy & Tenancy ADRs** | ADR 0006 (`Tenant -> Shop -> Channel` & Explicit `TenantContext` + Scoped RBAC-ready P08); ADR 0007 (Customer Identity, Phone Normalization & Duplicate Warning P05 + Ad Attribution Separation) | 3–4 files | High |
| **Phase B2 — Core Domain & Sync ADRs** | ADR 0008 (Order/Payment Lifecycle P04/P07 & External Authority Sync with Stale-Event Protection P06); ADR 0009 (Provider-Neutral AI Architecture, Typed Slots & Handoff Timeout P01–P03 + M1 validation of `laravel/ai` vs custom adapter) | 3–4 files | High |
| **Phase B3 — Critical Flows & Channel Contracts** | `docs/architecture/CRITICAL_FLOWS.md` (Website, Messenger, WhatsApp end-to-end sequence diagrams + queued webhook/retry contracts + Vue Router vs Inertia evaluation note) | 2–3 files | Medium |
| **Phase B4 — Golden Behavioral Test Specifications** | `docs/engineering/GOLDEN_TEST_SPECS.md` (Checkable behavioral specs migrating the 164 v1 tests + 6 Python evals + new P01–P08 & multi-shop/WhatsApp invariants) | 2–3 files | Medium |
| **Phase B5 — M1 Verification & Review Packet** | Update `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `docs/project/HANDOFF.md`, run validator + fixture tests + CI, submit M1 to Reviewer & Topu for M1 exit approval | 3 files | Low |

---

## 5. Prioritized M1 Architecture & Domain Risks

| Priority | Risk | Impact | Architectural Mitigation |
|---|---|---|---|
| **P0** | Cross-tenant or cross-shop leak in HTTP, webhooks, or queued jobs | Tenant A accesses/mutates Tenant B data | Composite `(id, tenant_id)` FKs, fail-closed `TenantContext`, server-only channel lookup, mandatory tenant-bound job middleware, cross-tenant `404` tests |
| **P0** | AI approves refund (P01), replies in `HUMAN` mode (P02), or verifies payment screenshot (P04) | Direct financial loss & policy violation | Structural separation: AI has zero refund/payment-confirm tools; pipeline gates short-circuit AI when `handling_mode == HUMAN`; payment proof stays `SUBMITTED` until admin confirms |
| **P1** | Duplicate handoff timeout apologies or silent auto-return to AI (P03) | Customer spam or broken human takeover | `HandoffEpisode` unique idempotency key per episode; skip if merchant replied; zero code path auto-switches `HUMAN -> AI` |
| **P1** | Out-of-order external inventory webhook overwrites fresher stock/price (P06) | Overselling or wrong pricing | Monotonic `source_version` / `source_occurred_at` guard per external mapping; stale events audited and ignored |
| **P1** | Silent customer auto-merge or order rejection on duplicate phone (P05) | Corrupted customer records or lost sales | Primary lookup by tenant-scoped `normalized_phone`, emit `duplicate_phone_warning` only, never reject orders or auto-merge unverified channel identities |
| **P1** | Divergent sales flows between Website, Messenger, and WhatsApp | Inconsistent pricing, order capture, or handoff behavior | Single `SalesConversationOrchestrator` + single `OrderService` invoked identically by all three thin channel adapters |
| **P2** | Conflict between P07 (never delete order) and Meta/GDPR data-deletion requests | Compliance/App Review rejection | Open decision D1 (§6 below): confirm PII anonymization/redaction on verified deletion requests while retaining immutable non-PII order ledgers |

---

## 6. Open Decisions Requiring Topu Approval (Before M1 Phase B)

Per `DECISION_POLICY.md` (no business rule invented):

### Decision D1: Data Retention & Customer/Meta Data-Deletion vs P07 (Order Never Delete)
- **Issue:** P07 locks that orders are **never deleted** (cancel only), while Meta App Review (`/data-deletion`) and privacy laws require honoring customer data-deletion requests, and retention periods remain `OPEN`.
- **Why it matters:** M1 must define the exact data lifecycle contract so M2 schema supports deletion requests without violating P07 financial/audit integrity.
- **Recommendation:** On a verified customer data-deletion request, **anonymize/redact PII** (`customer_name`, `phone`, `delivery_address`, message text, external channel ID) while preserving the non-PII order record (amounts, timestamps, status) and audit trail; keep retention period merchant-configurable later (no auto-purge by default in first release).
- **Alternatives:** Retain all data indefinitely with manual-only handling (risks Meta App Review friction); hard-delete cancelled orders (violates P07).
- **Approval required:** **Yes (Topu).**

### Decision D2: Minimal Role Split Under P08 (Scoped RBAC-Ready)
- **Issue:** P08 locks scoped RBAC-ready with full RBAC deferred. We need confirmation of the minimal fixed role boundary for M1/M2 policies.
- **Why it matters:** Prevents repeating the v1 security gap where any merchant member could rotate AI keys or disconnect Facebook Pages.
- **Recommendation:** Lock two operational tiers in M1 Policies (`owner`/`admin` = manage shops, channels, secrets/BYOK keys, policies, pricing, payment confirmation, team; `staff` = inbox replies, AI/HUMAN toggle, order confirm/cancel — no secret/channel/pricing mutations), with optional `shop_id` scoping on membership ready in schema.
- **Alternatives:** Single flat `member` role until full RBAC (leaves P0 secret-access risk open); full custom permission matrix now (violates P08 deferral).
- **Approval required:** **Yes (Topu + Reviewer).**

### Decision D3: Handoff Alert Channel in First Release (P02/P03)
- **Issue:** P02/P03 define handoff and timeout apology to the customer, but not whether first-release merchant alerts are **dashboard inbox badge/list only** or also **email/push**.
- **Why it matters:** Determines whether M1/M2 needs notification-channel preferences and SMTP dependency for handoff SLA.
- **Recommendation:** First release = **dashboard inbox indicator/queue filter only**; email/push/webhook merchant notifications deferred behind an internal domain event (`ConversationHandedOff`) so they plug in cleanly later.
- **Alternatives:** Add email notifications in first release (requires SMTP configuration per deployment).
- **Approval required:** **Yes (Topu).**

---

## 7. M1 Acceptance Criteria (Verifiable Gate Before M2)

M1 is complete **only** when all criteria below are satisfied:
1. **Phase A plan & domain model reviewed** by Reviewer and **Decisions D1–D3 approved** by Topu.
2. **All 8 locked policies (`P01–P08`)** are explicitly encoded in domain invariants, state transitions, and ADRs with zero contradictions.
3. **Architecture & domain ADRs (`0006–0009`)** are written, indexed, and approved by Reviewer (including explicit M1 validation of `laravel/ai` and Vue Router vs Inertia before any M2 commitment).
4. **Module boundaries & tenancy contract** enforce `TENANT -> MULTIPLE SHOPS -> CHANNELS`, explicit server-side `TenantContext`, composite tenant FKs, and zero channel/AI provider leakage into Domain.
5. **Critical flows (`CRITICAL_FLOWS.md`)** cover Website, Facebook Messenger, and WhatsApp over one shared sales core, including queued idempotent webhooks, retries, P03 timeout apology, P04 payment proof, and P06 external sync stale-event guard.
6. **Golden behavioral test specification (`GOLDEN_TEST_SPECS.md`)** covers salvaged v1 invariants + P01–P08 + multi-shop/cross-tenant/WhatsApp cases with checkable facts (never brittle AI wording).
7. **Governance & CI green:** `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`, and both GitHub Actions workflows (`engineering-os.yml`, `ci.yml`) pass; zero app/UI/production changes made in M1.
8. **Independent Reviewer approval** of M1 `REVIEW_PACKET.md` and **Topu's explicit M1 sign-off** before M2 begins.
