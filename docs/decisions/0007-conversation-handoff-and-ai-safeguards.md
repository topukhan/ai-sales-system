# ADR 0007 — Conversation, Handoff & AI Safeguards

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Status:** Accepted (Reviewer approved 2026-12-27). Amended 2026-12-28 (Reviewer approved the same day).
- **Depends On:** [ADR 0006 — Tenancy hierarchy, composite isolation & scoped access](0006-tenancy-hierarchy-and-scoped-access.md)
- **Authority Inputs:** [INTENT.md](../../INTENT.md), [M1_PHASE_A_DESIGN.md](../architecture/M1_PHASE_A_DESIGN.md), [BUSINESS_RULES.md](../product/BUSINESS_RULES.md) (`P01–P03`, `D2`, `D3`)

## Amendment 2026-12-28 (Topu decision Q7, [ADR 0010](0010-sales-turn-tools-and-order-authority.md), [ADR 0011](0011-reliable-inbound-and-outbound-messages.md))
Where the text below differs, this section wins.
1. An unknown question no longer moves the chat to `HUMAN`. It is saved for the merchant and the AI continues (ADR 0010 §5). The first transition row and `CH-01` are changed below.
2. AI failure and sending failure mark the chat `WAITING_MERCHANT`; they do not switch it to `HUMAN`.
3. `conversation_mode` and `conversation_slots` are replaced by `order_drafts`. `handling_mode` and `inbox_status` stay.
4. Delivery states and the check before sending follow ADR 0011. A manual reply is `SENT` only with provider evidence.
5. The timeout must be started by the system itself, not only be callable. `apology_sent_at` is set when the apology is `SENT`.
6. The audit row of a rejected transition is written outside the transaction that rolls back.

## Context
Website, Facebook Messenger, and WhatsApp share one sales core (`SalesConversationOrchestrator`). In v1 `platform/`, synchronous replies and mixed AI/state logic risked race replies after human takeover and duplicated channel orchestration. M1 locks strict server-enforced handoff controls: `HUMAN` blocks AI, pre-send recheck aborts in-flight AI replies, timeout sends at most one idempotent apology with zero auto-return to `AI`, and every action is tenant/shop-scoped and auditable.

## Decision

### 1. Shared Conversation Core & State Model (Tenant/Shop-Scoped)
All three thin channel adapters route inbound events into one `Conversations` module owning `conversations`, `conversation_slots`, `handoff_episodes`, and `messages` (composite `(id, tenant_id)` and `(shop_id, tenant_id)` FKs per `ADR 0006`). Domain classes import zero AI SDK or channel SDK clients.

Orthogonal state axes:
- `handling_mode`: `AI | HUMAN`
- `conversation_mode`: `BROWSING | ORDERING | CONFIRMING | HANDOFF`
- `inbox_status`: `OPEN | WAITING_CUSTOMER | WAITING_MERCHANT | CLOSED`
- `messages.delivery_status`: `PENDING | SENT | FAILED_RETRYABLE | FAILED_PERMANENT | SKIPPED_HUMAN_TAKEOVER | SKIPPED_CLOSED | SKIPPED_WINDOW_EXPIRED`

**Typed slots (`conversation_slots`):** Every slot records provenance (`ai_inferred | customer_provided | merchant_verified | authoritative`). AI proposes replies/slots only; domain services validate catalog/pricing/policy (`P01`: refund answered strictly from `ShopPolicy.refund_policy_text`, else handoff; AI has zero refund-approval or payment-verification tools).

### 2. Explicit Transition Allowlist & Rejection Rules
Every state mutation runs inside `DB::transaction` + `SELECT ... FOR UPDATE` on `conversations` (and active `handoff_episodes`). Disallowed transitions throw `DomainTransitionException` (`422` HTTP / audited rejection) with zero state write.

| Current (`handling` / `mode` / `inbox`) | Event / Actor | Guard (`lockForUpdate`) | Next State | Atomic Effects |
|---|---|---|---|---|
| `AI / * / !=CLOSED` | Missing refund policy, refund or return beyond the policy, complaint, or human request (`P01`, `P02` as amended) | `handling_mode == AI` | `HUMAN / HANDOFF / WAITING_MERCHANT` | Create `HandoffEpisode(episode_id, started_at, timeout_at)`, send 1 ack, audit `handoff.triggered` |
| `AI / * / !=CLOSED` | Authorized member sets `HUMAN` (`D2`) | Scope verified | `HUMAN / HANDOFF / WAITING_MERCHANT` | Create `HandoffEpisode`, audit `handoff.mode_toggled` |
| `HUMAN / HANDOFF / !=CLOSED` | Inbound customer message (`P02`) | `handling_mode == HUMAN` | Unchanged | Persist customer message only; **AI BLOCKED** (0 AI calls/jobs), audit `ai.reply_blocked_human` |
| `HUMAN / HANDOFF / !=CLOSED` | Authorized member manual reply (`D2`) | Scope verified; channel window valid | `HUMAN / HANDOFF / WAITING_CUSTOMER` | Persist + queue outbound send; set `episode.first_human_reply_at = now` if null; audit `conversation.manual_reply` |
| `HUMAN / HANDOFF / !=CLOSED` | Authorized member sets `AI` (`P02`, `D2`) | Scope verified (human actor only) | `AI / BROWSING / OPEN` | Set `episode.resolved_at = now`; audit `handoff.mode_toggled` |
| `* / * / CLOSED` | Inbound customer message | Website vs Messenger/WhatsApp | Website: **REJECT `422`**; Meta/WA: new `AI / BROWSING / OPEN` row | Closed chat never silently reopens on customer input; only authorized member reopens `CLOSED -> OPEN` |
| Any disallowed transition | e.g. system/timeout `HUMAN -> AI`, reply on `CLOSED` | Guard fails | **REJECTED** | Throw `DomainTransitionException`, zero write, audit `conversation.transition_rejected` |

### 3. Mandatory Safeguards (Enforced Under Lock)
1. **`HUMAN` Blocks AI (`P02`):** Inbound ingestion checks `conversation.handling_mode` before dispatching any AI job. In `HUMAN` mode, **zero** AI job is queued and **zero** AI reply is generated.
2. **Pre-Send Recheck (`AI -> HUMAN` / `CLOSED` Race):** Async AI workers execute LLM calls outside DB locks, then acquire `DB::transaction` + `lockForUpdate` on `conversations` immediately before persisting/sending the assistant reply. If `handling_mode !== AI` OR `inbox_status === CLOSED` OR a newer `merchant` message arrived after the trigger message -> **ABORT send**, store no outbound send (status `SKIPPED_HUMAN_TAKEOVER` / `SKIPPED_CLOSED`), audit `ai.reply_aborted_human_takeover` / `ai.reply_aborted_closed`.
3. **Timeout No Auto-AI & Idempotent Single Apology (`P03`):**
   - `HandoffEpisode` stores `timeout_at = started_at + shop_policies.handoff_timeout_minutes` (null/disabled if unconfigured).
   - Scheduled timeout worker locks `(handoff_episodes, conversations)` with `lockForUpdate` and fires **only** when: `handling_mode == HUMAN`, `inbox_status != CLOSED`, `resolved_at IS NULL`, `first_human_reply_at IS NULL`, `apology_sent_at IS NULL`, and `now >= timeout_at`.
   - Inserts at most one message using unique DB key `client_message_id = handoff_apology:{conversation_id}:{episode_id}`, sets `apology_sent_at = now`, queues outbound send if channel window open (else `SKIPPED_WINDOW_EXPIRED`), and audits `handoff.apology_sent` / `handoff.apology_skipped_window`.
   - **Hard Invariant:** Timeout **never** switches `HUMAN -> AI`. Concurrent workers/retries produce **zero** duplicate apologies.

### 4. Tenant/Shop Isolation, D3 Minimal Inbox & Auditability
- **Tenant/Scope Enforcement (`ADR 0006`):** Every dashboard action and worker job binds `TenantContext` + `ShopContext` (`EnsureJobTenantContext` with `finally` clear). Cross-tenant or out-of-scope `Staff(shop|multi_shop)` access returns **`404`** (zero existence leak).
- **D3 Minimal Inbox Surface (No Notification Center):** Scoped inbox query returns ONLY: `handling_mode` (handoff indicator), `unanswered_handoff_count`, `takeover_status` (`assigned_user_id` / waiting human), and active episode `timeout_apology_status` (`pending | apology_sent | human_replied | disabled`).
- **Sanitized Audit Events (`audit_logs`):** Append-only, carrying `(tenant_id, shop_id, actor_type, actor_id, event, subject_id, sanitized_metadata)` with zero secrets or raw provider payloads: `handoff.triggered`, `handoff.mode_toggled`, `handoff.apology_sent`, `handoff.apology_skipped_window`, `ai.reply_blocked_human`, `ai.reply_aborted_human_takeover`, `ai.reply_aborted_closed`, `conversation.manual_reply`, `conversation.transition_rejected`.

### 5. Required Verification Tests (`CH-01`–`CH-10`, Mandatory in M2 CI)
| ID | Scenario | Expected Deterministic Assertion |
|---|---|---|
| `CH-01` | Missing refund policy / refund approval ask / complaint / human request, in Bangla, Banglish and English (`P01`, `P02` as amended). An unknown question is **not** in this list; see `AC-R3-08` | Transitions `AI -> HUMAN/HANDOFF`, creates `HandoffEpisode`, audits `handoff.triggered` |
| `CH-02` | Customer messages while `handling_mode == HUMAN` | Message persisted; **0** AI provider calls; **0** assistant messages; audits `ai.reply_blocked_human` |
| `CH-03` | Admin takes over (`AI -> HUMAN`) or closes chat while AI job is in flight | Pre-send `lockForUpdate` aborts send (`SKIPPED_HUMAN_TAKEOVER`/`SKIPPED_CLOSED`); **0** outbound sends; audited |
| `CH-04` | `now >= timeout_at` with no human reply (`P03`) | Exactly **1** apology (`handoff_apology:{conv}:{ep}`); `apology_sent_at` set; `handling_mode` **stays `HUMAN`**; audited |
| `CH-05` | Two concurrent/retried timeout jobs fire for same `episode_id` | Still exactly **1** apology row/send; **0** duplicates |
| `CH-06` | Authorized member sends manual reply before `timeout_at` | `first_human_reply_at` set; later timeout job sends **0** apology; `handling_mode` stays `HUMAN` |
| `CH-07` | Authorized member toggles `HUMAN -> AI` | `resolved_at` set; returns `AI / BROWSING`; audited; next handoff creates a new `episode_id` |
| `CH-08` | Invalid transition (system `HUMAN -> AI`, Website reply on `CLOSED`, unauth toggle) | Rejected `422`/`401`/`403`; zero state mutation; audited |
| `CH-09` | Cross-tenant user or out-of-scope `Staff(shop)` reads inbox or toggles/replies | `404` (zero existence leak, zero mutation) |
| `CH-10` | Scoped inbox query (`D3`) | Returns handoff indicator, unanswered count, takeover & timeout/apology status for allowed shops only; zero notification-center writes |

## Alternatives Considered
1. **Check `handling_mode` only at job dispatch (no pre-send recheck):** Rejected — allows in-flight LLM responses to send after admin takeover, violating `P02`.
2. **Auto-return `HUMAN -> AI` after timeout:** Rejected — explicitly forbidden by locked `P03`.
3. **Cache-only dedup for timeout apologies:** Rejected — cache eviction causes duplicate customer apologies; DB `lockForUpdate` + unique `client_message_id` is durable.

## Consequences
- **Positive:** Race-free `HUMAN` enforcement, durable single-apology idempotency, unified 3-channel behavior, and full audit trail.
- **Trade-off:** Extra `lockForUpdate` read before outbound AI dispatch and dedicated `handoff_episodes` table.

## Revisit Trigger
Revisit if a future release adds a dedicated notification center (post-D3) or configurable SLA escalation chains.
