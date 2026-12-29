# Critical Channel Integration & End-to-End Flows (`CRITICAL_FLOWS.md`)

- **Milestone:** `M1 — Domain & Architecture Foundation` (**Batch B5 — Channel Integration & Shared Core Flows**)
- **Accepted Foundations (Kept Intact):** [ADR 0006](../decisions/0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md), [ADR 0008](../decisions/0008-policy-grounding-and-ai-tool-boundaries.md), [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md)

> **Amended 2026-12-28.** The conversation turn, order creation and sending follow [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md) and [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md). Flows A and B below are updated; the diagram shows the M2 shape and is replaced when R2 and R3 are built.

## 1. Thin Channel Adapters -> One Shared Sales Core
Website Widget, Facebook Messenger, and WhatsApp Business Cloud API **contain zero sales, pricing, policy, handoff, or order rules**. Each adapter handles only auth/signature verification, server-side `(tenant_id, shop_id, channel_id)` resolution, idempotency extraction, DTO normalization (`InboundChannelMessageDTO`), and outbound transport delivery (`OutboundChannelAdapter`).

| Channel | Inbound Entry & Auth | Server Tenant/Shop Binding | Dedup Key | Ignored / Guarded Events | Outbound Delivery & Window |
|---|---|---|---|---|---|
| **Website Widget** | Public `/api/widget/*` + exact normalized `Origin` + `X-Visitor-Token` (30d TTL) + per-IP/widget rate limits | Active `channels(type=website, external_identifier=public_id)` | `(conversation_id, client_message_id)` | Disabled widget (`403`), bad origin/token (`403`/`404`), closed chat (`422` no reopen) | Persisted message fetched via cursor `?after_id=`; `no-store` |
| **Facebook Messenger** | Raw-body `X-Hub-Signature-256` HMAC `hash_equals` **before** JSON parse (`403`); `hub_mode`/`hub_verify_token` | Verified `page_id` -> `(tenant_id, shop_id, channel_id)`; payload tenant ignored | `(tenant_id, channel_id, mid)` | Echoes, delivery/read receipts ignored; unknown `page_id` -> `200` drop + audit | Queued Graph v25 send + `appsecret_proof`; `debug_token` on connect (OAuth preferred); >24h -> `SKIPPED_WINDOW_EXPIRED` |
| **WhatsApp Cloud API** | Raw-body `X-Hub-Signature-256` HMAC `hash_equals` **before** JSON parse (`403`); verify token | Verified `phone_number_id` -> `(tenant_id, shop_id, channel_id)`; payload tenant ignored | `(tenant_id, channel_id, wamid)` | Status/delivery callbacks update `delivery_status` only (0 AI calls); unknown ID -> `200` drop + audit | Queued Cloud API send; WA phone normalized (`P05`) -> `ChannelIdentity`; >24h -> `SKIPPED_WINDOW_EXPIRED` |

**Secret Hygiene (All Channels):** Credentials encrypted at rest (`encrypted` cast, `$hidden`, write-only dashboard API; `Staff` `403` per `ADR 0006`); logs/audits record HTTP status + numeric error codes only — never raw tokens or Graph bodies.

## 2. Shared End-to-End Sequences (B1–B4 Safeguards Preserved)

```mermaid
sequenceDiagram
    participant CH as Channel Adapter (Web / Messenger / WA)
    participant ING as Queued Ingestion + Dedup
    participant ORCH as SalesConversationOrchestrator
    participant AI as AiGatewayContract (Worker)
    participant DB as MySQL 8.x (lockForUpdate)

    CH->>ING: Verify auth/HMAC -> resolve (tenant,shop,channel)
    ING->>DB: Tx insert webhook_events/message (unique dedup key)
    ING-->>CH: Fast 200 / 202 (zero sync LLM or Graph I/O)
    ING->>ORCH: Dispatch TenantAwareJob (JobTenantContext + finally clear)
    ORCH->>DB: Check handling_mode (ADR 0007)
    alt handling_mode == HUMAN
        ORCH->>DB: Audit ai.reply_blocked_human (0 AI calls)
    else handling_mode == AI
        ORCH->>AI: Grounded Policy/Catalog snapshot + allowlisted tools (ADR 0008)
        AI-->>ORCH: Validated reply / draft / handoff proposal
        ORCH->>DB: lockForUpdate recheck (handling_mode==AI & !=CLOSED)
        alt Takeover or Closed occurred in flight
            ORCH->>DB: Mark SKIPPED_HUMAN_TAKEOVER/CLOSED + audit (0 send)
        else Still AI & Open
            ORCH->>DB: Persist assistant reply
            ORCH->>CH: Queue OutboundChannelAdapter send (24h window guard)
        end
    end
```

### Flow A — Order, Payment Proof & Cancel-Only (`ADR 0009`)
1. Customer accepts the server's sent quote on any channel (ADR 0010 §3) -> `OrderService` revalidates availability (`D1`/`P06`) & `bcmath` totals, normalizes phone (`P05`), creates `Order(PENDING)` (duplicate tenant phone sets `duplicate_phone_warning=true`, never rejects), and links order timeline to conversation.
2. Customer sends payment screenshot/trx ID -> `submitPaymentProof` creates `OrderPaymentSubmission(SUBMITTED)` (`P04`); `Order.status` stays `PENDING`, `advance_paid` unchanged.
3. Authorized `Owner`/`Admin` verifies payment under `lockForUpdate` (`Staff` `403`) -> updates `advance_paid`/`due_amount`/`cod_collectible`; approval `PENDING -> CONFIRMED` is a separate step by a person and does not wait for payment (amended 2026-12-28).
4. Cancel (`P07`) transitions to terminal `CANCELLED` (zero `DELETE` route, `405`), clears active conversation order slots, and sets post-cancel slot boundary.

### Flow B — Handoff & `P03` Timeout Scheduler (`ADR 0007`)
1. One unknown question goes to the merchant and the AI continues (amended 2026-12-28). Missing/ambiguous refund policy (`P01`/`ADR 0008`), complaint, or human request transitions `AI -> HUMAN`, creates `HandoffEpisode(timeout_at)`, and surfaces D3 indicators in scoped inbox (`Owner`/`Admin`/`Staff` in-scope only).
2. Timeout job locks `(handoff_episodes, conversations)` -> sends **at most 1** idempotent apology (`handoff_apology:{conv}:{ep}`) if no human replied; **never** auto-returns `HUMAN -> AI`.

### Flow C — External Authoritative Sync (`D1`, `P06`, `ADR 0009`)
1. Merchant site/API sends signed webhook -> raw-body HMAC (`403` fail) -> server-resolved `(tenant_id, shop_id, product_source_id)` -> unique `external_event_id` dedup -> queued `TenantAwareJob`.
2. Worker acquires `lockForUpdate` on `availability_records` -> stale check: **`source_version` is strictly authoritative whenever available** (`incoming_source_version <= last_source_version` -> `IGNORED_STALE` + audit; a higher `incoming_source_version` applies unconditionally — **timestamp skew never rejects a higher version**). **`occurred_at` is evaluated ONLY when no `source_version` is provided** (`incoming_occurred_at <= last_source_occurred_at` -> `IGNORED_STALE` + audit). Accepted updates apply atomically and advance `last_source_version` / `last_source_occurred_at` / `synced_at`. `INTERNAL` shops reject external webhooks (`409`); `EXTERNAL_API` shops reject manual stock overwrites (`422`).

## 3. M1 Architectural Evaluation for M2 Commitments (Closing M0 R1)
- **AI Transport (`laravel/ai` vs Thin HTTP Adapter):** **Defer lock to M2 spike behind `AiGatewayContract` (`ADR 0008`).** Adopt `laravel/ai` in M2 only if it supports Laravel 13 + per-merchant runtime BYOK keys + structured output + deterministic fakes cleanly; otherwise implement a thin Laravel `Http` adapter. Domain remains untouched either way.
- **Frontend Routing (Inertia.js v2 vs Vue Router SPA):** **Recommend Inertia.js v2 + Vue 3 + strict TypeScript** for Merchant Dashboard (session auth, thin controllers, zero duplicate token/SPA auth stack) while keeping the Website Widget a tiny standalone JS bundle against `/api/widget/*`. Final bundle/CSRF check verified during M2 scaffold.
