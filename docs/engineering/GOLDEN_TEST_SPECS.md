# Golden & Negative Test Specifications (`GOLDEN_TEST_SPECS.md`)

- **Milestone:** `M1 — Domain & Architecture Foundation` (**Batch B5 — M2 Verification Gate**)
- **Rule:** Assert deterministic state, HTTP status, DB rows, outbound send counts, and audit events — **never** brittle AI prose. Every case below is mandatory in M2/M3 CI (MySQL 8.x for composite FK & lock tests).

> **Amended 2026-12-28.** For R1–R8 the binding list is [V2_ACCEPTANCE_CRITERIA.md](V2_ACCEPTANCE_CRITERIA.md), including its rules for a PASS. The specs here stay valid unless an ADR amendment changes them. Changed: `CH-01`, `PA-07`, `PA-09`, `OS-03`, `OS-04`, `CI-04` (an echo without our delivery ID is saved as a merchant message). What M2 really proved is in the [gate report §0](../project/M2_RELEASE_GATE_REPORT.md).

## 1. Channel Integration Test Specs (`CI-01`–`CI-08`)
| ID | Given | When | Deterministic Expected Outcome |
|---|---|---|---|
| `CI-01` | Active shop with Website, Messenger, WhatsApp channels & product P | Same browse -> order -> handoff sequence runs on all 3 channels | All 3 invoke identical `SalesConversationOrchestrator` & `OrderService`; identical `bcmath` order snapshot, `PENDING` state, and `HandoffEpisode` |
| `CI-02` | Messenger or WhatsApp webhook endpoint | `POST` with missing/invalid `X-Hub-Signature-256` | `403` **before** JSON parse; 0 `webhook_events`, 0 messages, 0 jobs |
| `CI-03` | Valid inbound event (`mid` / `wamid` / `client_message_id`) | Delivered twice concurrently/sequentially | 1 message row, 1 job, 0 duplicate AI replies or orders; second returns `200`/`IGNORED_DUPLICATE` |
| `CI-04` | Messenger echo/delivery/read OR WhatsApp status webhook | Signed webhook arrives | `200`; updates `delivery_status` (WA) only; 0 customer messages, 0 AI jobs |
| `CI-05` | Website widget (`allowed_origins`, 30d token TTL, `CLOSED` chat) | Bad origin, disabled widget, expired token, or message on `CLOSED` | `403`/`404` (0 writes); `CLOSED` visitor message returns `422` (never reopens) |
| `CI-06` | Messenger/WhatsApp conversation >24h since last customer message | Outbound manual reply or `P03` timeout apology executes | Marked `SKIPPED_WINDOW_EXPIRED`, audited, 0 infinite retries, `handling_mode` unchanged |
| `CI-07` | Multi-tenant channels + webhook with forged `tenant_id`/`shop_id` or unknown `page_id`/`phone_number_id` | Signed webhook arrives | Forged payload IDs ignored (server mapping wins); unknown channel -> `200` drop + sanitized audit |
| `CI-08` | Connected channel credentials & merchant AI key | Saved, rotated, errored on outbound Graph/AI call | Encrypted in DB, `$hidden` from API, `Staff` denied `403`, 0 tokens in logs/audit/exceptions |

## 2. All 7 Mandatory Safeguards Traceability Matrix (B1–B5 Unified)
| # | Mandatory Safeguard | Authoritative ADR | Mandatory Deterministic Test IDs |
|---|---|---|---|
| 1 | **`HUMAN` blocks AI** (`P02`) | [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md) | `CH-01`, `CH-02`, `CI-01` |
| 2 | **Recheck before send** (`AI -> HUMAN` / `CLOSED` race) | [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md) | `CH-03` |
| 3 | **Timeout no auto-AI + idempotent apology** (`P03`) | [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md) | `CH-04`, `CH-05`, `CH-06`, `CI-06` |
| 4 | **Payment claim ≠ verified** (`P04`) | [ADR 0008](../decisions/0008-policy-grounding-and-ai-tool-boundaries.md), [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md) | `PA-04`, `PA-05`, `OS-03`, `OS-04` |
| 5 | **Idempotent webhooks** (channel & external sync) | [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md), [CRITICAL_FLOWS](../architecture/CRITICAL_FLOWS.md) | `OS-07`, `OS-08`, `CI-02`, `CI-03`, `CI-04` |
| 6 | **Stale event no overwrite** (`D1`, `P06`) | [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md) | `OS-06`, `OS-09` |
| 7 | **Invalid transition reject** (zero `DELETE` on orders, `P07`) | [ADR 0007](../decisions/0007-conversation-handoff-and-ai-safeguards.md), [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md) | `CH-08`, `OS-05`, `CI-05` |
| + | **Tenant/Shop isolation, D2 Scoped Roles & Policy/Tool Auth** | [ADR 0006](../decisions/0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0008](../decisions/0008-policy-grounding-and-ai-tool-boundaries.md) | `NT-01`–`NT-08`, `CH-09`, `CH-10`, `PA-01`–`PA-10`, `OS-01`, `OS-02`, `OS-10`, `CI-07`, `CI-08` |

**Total M1 Specified Tests:** 46 deterministic cases (`NT` 8 + `CH` 10 + `PA` 10 + `OS` 10 + `CI` 8) across tenancy, handoff, policy/AI, orders/sync, and 3-channel integration.

## 3. v1 Salvage Test Coverage Mapping (164 PHPUnit Tests + 6 Python Evals)
All behavioral buckets from [SALVAGE_INVENTORY.md](../project/SALVAGE_INVENTORY.md) are accounted for in M2/M3:

| v1 Salvage Bucket | v1 Count | Rebuild Mapping |
|---|---:|---|
| Conversation State Machine & Context | 50 | `CH-01`–`CH-10` + `PA-01`–`PA-10` + typed-slot state tests (`BROWSING/ORDERING/CONFIRMING/HANDOFF`, bare-ordinal, 30m expiry, post-cancel slot boundary) |
| Messenger External Behavior | 27 | `CI-01`–`CI-08` (queued HMAC, `mid` dedup, echo/receipt ignore, `debug_token`, 24h window, trilingual order capture) + WhatsApp parity |
| Security, Isolation & Abuse | 36 | `NT-01`–`NT-08` (MySQL 8.x composite FK, D2 Staff/Admin/Owner, worker `finally` reset) + `CI-05`, `CI-07`, `CI-08` + rate-limit/header tests |
| Orders, Pricing & Catalog | 24 | `OS-01`–`OS-10` (`bcmath` snapshots, `D1`/`P06` sync, `P04` payment proof, `P07` cancel-only, CSV import row errors, ordered-product `409`) |
| Inbox & Website Widget | 19 | `CH-09`, `CH-10` (D3 minimal inbox) + `CI-01`, `CI-05` (origin canonicalization, cursor polling, unified core) |
| Auth, Legal & Boilerplate | 8 | Non-enumerating auth/reset + session invalidation + public legal pages (`/privacy`, `/terms`, `/data-deletion`); drop 2 default `ExampleTest`s |
| Legacy Python Golden Evals (`eval/test-cases.json`) | 6 | Migrate Bangla/Banglish price, out-of-stock, unknown-catalog, and neutral-greeting cases into M2 Laravel golden evals before Python retirement |
