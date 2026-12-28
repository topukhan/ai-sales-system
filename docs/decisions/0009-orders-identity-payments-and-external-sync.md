# ADR 0009 — Orders, Customer Identity, Payments & External Sync

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Status:** Accepted (Reviewer approved 2026-12-27). Amended 2026-12-28 (Reviewer approved the same day).
- **Depends On:** [ADR 0006](0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0007](0007-conversation-handoff-and-ai-safeguards.md), [ADR 0008](0008-policy-grounding-and-ai-tool-boundaries.md)
- **Authority Inputs:** [INTENT.md](../../INTENT.md), [M1_PHASE_A_DESIGN.md](../architecture/M1_PHASE_A_DESIGN.md), [BUSINESS_RULES.md](../product/BUSINESS_RULES.md) (`P04–P07`, `D1`, `D2`)

## Amendment 2026-12-28 (Topu decisions Q3, Q4, [ADR 0010](0010-sales-turn-tools-and-order-authority.md))
Where the text below differs, this section wins.
1. An unpaid or unverified advance no longer blocks approval. The order records that it was approved with the advance not received.
2. Approval still requires the customer's confirmation to exist first, and never creates it.
3. Verification requires an amount above zero. `advance_paid` is the sum of verified amounts.
4. A claim is accepted on `PENDING` and `CONFIRMED` orders. On `CANCELLED` it is saved and flagged. A later claim may move `VERIFIED` back to `PROOF_SUBMITTED`; `advance_paid` keeps the verified sum.
5. An order without a known delivery charge is saved with the charge not set. It cannot be approved until the charge is set and the new total was sent to the customer.
6. Line prices, charges and total stay fixed after approval. Paid, due and COD amounts change only through verified payments.
7. External sync (section 3) is built in R7, after the first release. Until then `EXTERNAL_API` cannot be selected.

## Context
Orders represent commercial agreements across Website, Messenger, and WhatsApp — distinct from catalog, inventory, customer identity, and ad attribution. M1 locks normalized phone + conversation ID identity with non-blocking duplicate warnings (`P05`), server-authoritative pricing & admin-only payment verification (`P04`), cancel-only order lifecycle (`P07`, `D1`), and authoritative external merchant sync via verified idempotent stale-protected webhooks (`D1`, `P06`).

## Decision

### 1. Customer Identity & Duplicate Phone Handling (`P05`)
- `customers` is tenant-scoped (`tenant_id`) with **`normalized_phone`** (canonical E.164 / BD `+8801XXXXXXXXX`) as primary contact identifier; every order also carries its immutable `conversation_id`.
- `channel_identities` (`tenant_id, shop_id, channel_id, external_user_id, nullable customer_id, link_status: unlinked|verified`) and `ad_attributions` stay strictly separate from `customers` and `orders`.
- **Duplicate = warning, never rejection:** `(tenant_id, normalized_phone)` is non-unique indexed. Matching an existing phone in the same tenant sets `orders.duplicate_phone_warning = true` and audits `order.duplicate_phone_warning` — never rejects the order and never auto-merges unverified `channel_identities`.

### 2. Server-Authoritative Orders, Payment Proof & Cancel-Only Lifecycle (`P04`, `P07`, `D1`)
- **Authoritative snapshot & idempotency:** `OrderService` revalidates availability and calculates `subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `cod_collectible` via `bcmath` (forged client/AI amounts ignored; confirmed totals immutable). Unique `(tenant_id, shop_id, conversation_id, idempotency_key)` collapses duplicate submissions to one order.
- **Payment claim ≠ verified (`P04`):** Customer payment claim/screenshot/trx ID creates `OrderPaymentSubmission(status=SUBMITTED)` and sets `payment_status = PROOF_SUBMITTED` only; `orders.status` remains **`PENDING`** and `advance_paid` stays unchanged. Only authorized `Owner`/`Admin` (`ADR 0006`) may mark `VERIFIED` (atomically updating `advance_paid`, `due_amount`, `cod_collectible` under `lockForUpdate`) or `REJECTED` (`-> AWAITING_PAYMENT`). Confirming while payment is waiting is **allowed and recorded** (amended 2026-12-28; it was rejected with `422`).
- **Cancel-only, never delete (`P07`, `D1`):** Zero `DELETE` route or delete path on `orders`; `order_items` uses `ON DELETE RESTRICT`; no anonymization engine in M1 (`D1`).
- **Explicit transition allowlist (`DB::transaction` + `lockForUpdate`):**
  - `order.status`: `PENDING -> CONFIRMED | CANCELLED`; `CONFIRMED -> CANCELLED` (authorized member with required `cancellation_reason` + audit); `CANCELLED -> []` (terminal).
  - `order.payment_status`: `NOT_REQUIRED -> PROOF_SUBMITTED`; `AWAITING_PAYMENT -> PROOF_SUBMITTED | VERIFIED`; `PROOF_SUBMITTED -> VERIFIED | AWAITING_PAYMENT`; `VERIFIED -> PROOF_SUBMITTED` (amended 2026-12-28).
  - Disallowed transitions (e.g. `CANCELLED -> CONFIRMED`, `DELETE` order) throw `DomainTransitionException` (`422` / `405`) + audit `order.transition_rejected`. Cancelling clears active conversation order slots and sets a post-cancel slot boundary.

### 3. Authoritative External Sync, Verified Idempotent Webhooks & Stale-Event Guard (`D1`, `P06`)
- **Source authority (`product_sources.authority_mode`):**
  - `EXTERNAL_API`: merchant site/DB is merchant-owned; exact price/stock synced via secure API/webhook with external system authoritative. Manual dashboard stock/price overwrites are **rejected (`422`)** (displayed read-only with `synced_at`).
  - `INTERNAL` (merchant has no website): our DB is authoritative; external sync webhooks are **rejected (`409`)**.
- **Verified & idempotent webhooks:**
  1. Verify raw-body HMAC-SHA256 (`hash_equals`) **before** JSON parsing (`403` on failure, zero DB writes).
  2. Resolve `(tenant_id, shop_id, product_source_id)` strictly server-side; ignore payload `tenant_id`/`shop_id`; unknown/inactive -> `200` drop + sanitized audit.
  3. Persist `webhook_events` with DB unique `(tenant_id, product_source_id, external_event_id)` (duplicate returns `200` `IGNORED_DUPLICATE`, zero duplicate jobs/writes) and dispatch queued `TenantAwareJob` (`ADR 0006`).
- **No stale overwrite (`P06`):** Inside `DB::transaction` + `lockForUpdate` on target `availability_records` / product row, if `incoming_source_version <= last_source_version` (or when unversioned, `incoming_occurred_at <= last_source_occurred_at`), **do NOT overwrite** — set `webhook_events.status = IGNORED_STALE` and audit `sync.stale_ignored`. Newer events apply atomically and advance `last_source_version`, `last_source_occurred_at`, and `synced_at`.

### 4. Required Verification Tests (`OS-01`–`OS-10`, Mandatory in M2 CI)
| ID | Scenario | Expected Deterministic Assertion |
|---|---|---|
| `OS-01` | Order created with phone + `conversation_id` + forged price + retry | Phone normalized, server `bcmath` snapshot kept, forged price ignored, duplicate idempotency key yields 1 order |
| `OS-02` | Order uses existing tenant `normalized_phone` (`P05`) | Order accepted (`PENDING`), `duplicate_phone_warning=true`, audited; zero unverified `ChannelIdentity` auto-merge |
| `OS-03` | Customer submits payment screenshot/trx ID (`P04`) | `OrderPaymentSubmission(SUBMITTED)` only; `order.status == PENDING`; `advance_paid == 0`; approval by an authorized member **succeeds**, records advance not received, full amount stays due (amended 2026-12-28) |
| `OS-04` | `Owner`/`Admin` verifies payment vs `Staff` attempt (`P04`, `D2`) | `Owner`/`Admin` enters the actual amount (missing or zero → `422`), sets `VERIFIED` + updates `advance_paid`/`due_amount`/`cod_collectible` + audit; `Staff` denied `403` |
| `OS-05` | `DELETE /orders/{id}` and `CANCELLED -> CONFIRMED` (`P07`) | Rejected `405` / `422` + audited; `PENDING -> CANCELLED` sets reason, clears conversation slots & boundary |
| `OS-06` | `INTERNAL` receives sync webhook; `EXTERNAL_API` receives manual stock edit (`D1`) | `INTERNAL` rejects `409`; `EXTERNAL_API` rejects manual overwrite `422` |
| `OS-07` | Sync webhook with invalid HMAC or forged `tenant_id` (`P06`) | `403` before JSON parse; zero DB writes |
| `OS-08` | Duplicate sync webhook (`same external_event_id`) | `200` `IGNORED_DUPLICATE`; zero duplicate writes/jobs |
| `OS-09` | Stale sync webhook (`version <= last_source_version` or older `occurred_at`) | `IGNORED_STALE`; fresher price/stock unchanged; audits `sync.stale_ignored` |
| `OS-10` | Cross-tenant or out-of-scope `Staff(shop)` access on orders/payments/sources | `404` / `403` (`ADR 0006`), zero existence leak |

## Alternatives Considered
1. **Unique constraint on `(tenant_id, normalized_phone)` or auto-merging on phone match:** Rejected — violates `P05` (shared/family phones must warn, not reject orders or merge unverified accounts).
2. **Last-write-wins external sync without monotonic version/timestamp check:** Rejected — delayed webhook retries overwrite fresher merchant stock/price, violating `P06`.
3. **Soft-deleting orders:** Rejected — violates `P07` cancel-only auditability.

## Consequences
- **Positive:** Preserves commercial audit history, eliminates fake payment confirmations, prevents duplicate/stale webhook corruption, and cleanly supports both website-integrated and semi-online merchants (`D1`).
- **Trade-off:** External sync requires per-source HMAC secret storage and monotonic `source_version`/`occurred_at` columns on `availability_records`.

## Revisit Trigger
Revisit if a future release introduces payment-gateway automated webhook settlement or full ERP inventory reservation.
