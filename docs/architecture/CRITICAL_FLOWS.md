# Critical Channel Integration & End-to-End Flows (`CRITICAL_FLOWS.md`)

- **Milestone:** `M1 — Domain & Architecture Foundation` (**Batch B5 — Channel Integration & Shared Core Flows**)
- **Accepted Foundations (Kept Intact):** [ADR 0006](../decisions/0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md), [ADR 0008](../decisions/0008-policy-grounding-and-ai-tool-boundaries.md), [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md)

> **Updated 2026-12-30.** Turn, orders and sending follow [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md) and [R4_PLAN](../project/R4_PLAN.md). Messenger is built in v2; the website widget (R5) and WhatsApp sending (R6) are not. The table below is the M1 design for all three channels.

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
    participant CH as Messenger
    participant ING as Webhook + record
    participant T as Turn (queued job)
    participant AI as Merchant's AI
    participant DB as Database
    participant OUT as Outbox

    CH->>ING: Signed webhook
    ING->>DB: Store event once, encrypted
    ING-->>CH: Fast answer
    ING->>T: Queue (a sweep every minute catches what is lost)
    T->>AI: Chat, shop facts, allowed tools (only while the chat is with the AI)
    AI-->>T: Tool calls and reply
    T->>DB: Check the chat again under lock
    T->>OUT: Server-written or checked reply
    OUT->>CH: Send; an unclear result is never repeated by itself
```

### Flow A — Order, Payment Claim & Cancel-Only (v2, R4)
1. The customer's details go into the draft of the chat. The server writes the quote with Confirm and Change.
2. A button or a typed yes: the server checks everything again and creates one `PENDING` order. A repeated phone only warns (`P05`).
3. "I paid" or a picture is saved as a claim (`P04`). Only Owner or Admin records the amount that arrived.
4. A person approves. Payment is not a condition; an amount that is not set, or a total the customer did not get, is (R4_PLAN §3a).
5. Cancel is terminal; orders are never deleted (`P07`).

### Flow B — Handoff & `P03` Timeout Scheduler (`ADR 0007`)
1. One unknown question goes to the merchant and the AI continues (amended 2026-12-28). Missing/ambiguous refund policy (`P01`/`ADR 0008`), complaint, or human request transitions `AI -> HUMAN`, creates `HandoffEpisode(timeout_at)`, and surfaces D3 indicators in scoped inbox (`Owner`/`Admin`/`Staff` in-scope only).
2. Timeout job locks `(handoff_episodes, conversations)` -> sends **at most 1** idempotent apology (`handoff_apology:{conv}:{ep}`) if no human replied; **never** auto-returns `HUMAN -> AI`.

### Flow C — External Authoritative Sync (`D1`, `P06`, `ADR 0009`)
1. Merchant site/API sends signed webhook -> raw-body HMAC (`403` fail) -> server-resolved `(tenant_id, shop_id, product_source_id)` -> unique `external_event_id` dedup -> queued `TenantAwareJob`.
2. Worker acquires `lockForUpdate` on `availability_records` -> stale check: **`source_version` is strictly authoritative whenever available** (`incoming_source_version <= last_source_version` -> `IGNORED_STALE` + audit; a higher `incoming_source_version` applies unconditionally — **timestamp skew never rejects a higher version**). **`occurred_at` is evaluated ONLY when no `source_version` is provided** (`incoming_occurred_at <= last_source_occurred_at` -> `IGNORED_STALE` + audit). Accepted updates apply atomically and advance `last_source_version` / `last_source_occurred_at` / `synced_at`. `INTERNAL` shops reject external webhooks (`409`); `EXTERNAL_API` shops reject manual stock overwrites (`422`).

## 3. M1 Architectural Evaluation for M2 Commitments (Closing M0 R1)
- **AI Transport (`laravel/ai` vs Thin HTTP Adapter):** **Defer lock to M2 spike behind `AiGatewayContract` (`ADR 0008`).** Adopt `laravel/ai` in M2 only if it supports Laravel 13 + per-merchant runtime BYOK keys + structured output + deterministic fakes cleanly; otherwise implement a thin Laravel `Http` adapter. Domain remains untouched either way.
- **Frontend Routing (Inertia.js v2 vs Vue Router SPA):** **Recommend Inertia.js v2 + Vue 3 + strict TypeScript** for Merchant Dashboard (session auth, thin controllers, zero duplicate token/SPA auth stack) while keeping the Website Widget a tiny standalone JS bundle against `/api/widget/*`. Final bundle/CSRF check verified during M2 scaffold.
