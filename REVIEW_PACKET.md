# Review Packet (`REVIEW_PACKET.md`) — M1 Phase A: Domain Model, State Transitions & Implementation Plan

> **Purpose:** Self-contained M1 Phase A review packet for **Reviewer (Architecture Authority)** and **Topu (Product Owner)**. No broad M1 Phase B authoring, no Laravel scaffolding, no app code, no UI changes, and no deployment have occurred.

## 1. Objective
Deliver **M1 Phase A** on branch `m1/phase-a-design` (branched from `main` at `d5c4ba0`): inspect M0/repo, lock the approved M1 Policy Baseline (`P01–P08`), and produce the minimal M1 Domain Model, State Transitions, staged M1 Phase B Implementation Plan, Prioritized Risks, Remaining Open Decisions (`D1–D3`), and Verifiable M1 Acceptance Criteria for Reviewer & Topu approval before Phase B begins.

## 2. Business Context
- M0 Engineering OS was approved (#1–#29) and merged to `main` (`abed743` / `d5c4ba0`).
- On 2026-12-27, Reviewer & Topu locked the **M1 Policy Baseline (`P01–P08`)** and authorized **M1 Phase A only first**:
  - **P01:** Refund merchant-policy only else handoff; AI never approves/promises refund.
  - **P02:** Unknown → `HUMAN`; admin controls `AI`/`HUMAN`; no AI reply in `HUMAN`.
  - **P03:** Handoff timeout merchant-configurable in minutes; one apology; no auto-return to `AI`; idempotent.
  - **P04:** AI never verifies payment; screenshot ≠ verified; order stays `PENDING`; admin confirms; minimal config.
  - **P05:** Phone primary + conversation ID; normalize phone; tenant-scoped; duplicate = warning not rejection.
  - **P06:** Merchant system authoritative if integrated else ours; verified webhook; idempotent; stale-event protection.
  - **P07:** Order never delete; cancel only.
  - **P08:** Scoped RBAC-ready; full RBAC deferred.

## 3. Requirements
- Minimal, explicit tenant isolation (`TENANT -> MULTIPLE SHOPS -> CHANNELS`), shared sales core, thin separate channel adapters (Website, Messenger, WhatsApp), zero invented business rules.
- No broad implementation (Phase B ADRs/flows/golden specs wait until Phase A plan is reviewed by Reviewer and open decisions are approved by Topu).
- Zero app code, zero scaffolding, zero UI changes (`UI changes: No`), zero deploy, full history & `archive/pre-rebuild-v1` preserved.

## 4. Proposed Changes (M1 Phase A on `m1/phase-a-design`)
Minimal 6-file design & governance batch (zero code/UI/migration changes):
1. [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) — P01–P08 domain invariants, 7-module modular monolith boundaries + Mermaid diagram, explicit tenant-isolation contract, 4 explicit state machines (Conversation/Handoff/Timeout, Order/Payment, Webhook/Delivery, External Sync), staged Phase B plan (B1–B5), risks, open decisions D1–D3, and 8 M1 acceptance criteria.
2. [docs/product/BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md) — Records locked `P01–P08` and narrows remaining `OPEN` items to D1–D3.
3. [INTENT.md](INTENT.md) — Syncs §8 with locked `P01–P08` and remaining open decisions D1–D3.
4. [CURRENT_STATE.md](CURRENT_STATE.md) — Records M1 Phase A status and blockers on `m1/phase-a-design`.
5. [REVIEW_PACKET.md](REVIEW_PACKET.md) — This M1 Phase A review packet.
6. [docs/project/HANDOFF.md](docs/project/HANDOFF.md) — Appends dated M1 Phase A handoff entry.

## 5. Affected Modules
- Documentation & architecture planning only (`docs/architecture/`, `docs/product/`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `docs/project/HANDOFF.md`).
- **Untouched:** `main` (`d5c4ba0`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, and legacy Python files.

## 6. Architectural Implications
- Establishes 7 cohesive modules with single table/invariant ownership (`Tenancy`, `Channels`, `Catalog`, `Customers`, `Conversations`, `Orders`, `Audit`) and inward dependency direction (`Http/Adapters -> Application -> Domain <- Infrastructure`).
- Separates orthogonal conversation states (`handling_mode: AI|HUMAN`, `conversation_mode: BROWSING|ORDERING|CONFIRMING|HANDOFF`, `inbox_status`) plus `HandoffEpisode` idempotency keys to enforce P02/P03 cleanly without v1's untyped JSON flags.
- Separates `order.status` (`PENDING|CONFIRMED|CANCELLED`, no delete — P07) from `order.payment_status` and `OrderPaymentSubmission` (`SUBMITTED|VERIFIED|REJECTED` — P04).
- Separates `Customer` (`normalized_phone` primary, duplicate warning only — P05) from `ChannelIdentity` and `AdAttribution`.
- Protects external catalog/stock webhooks with server-side tenant resolution, raw-body verification, event dedup, and monotonic `source_version`/`occurred_at` stale-event rejection (P06).
- Keeps M0 stack/SDK findings (`laravel/ai`, Vue Router vs Inertia) explicitly **uncommitted** until M1 Phase B ADR validation.

## 7. Risks
- **P0:** Cross-tenant/shop leak in HTTP, webhooks, or queued jobs; AI leaking into refund approval (P01), `HUMAN` replies (P02), or payment verification (P04).
- **P1:** Duplicate P03 timeout apologies or auto-return to AI; stale P06 webhooks overwriting fresh stock; P05 silent auto-merge or order rejection; Website/Messenger/WhatsApp orchestration divergence.
- **P2:** P07 never-delete invariant vs Meta/GDPR customer data-deletion requests (surfaced as Open Decision D1).

## 8. Research References
- Inspected repository authoritative docs (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, ADRs `0001–0005`, `SALVAGE_INVENTORY.md`, `LARAVEL_ECOSYSTEM.md`, `NUNO_MADURO_PRACTICES.md`, `BUSINESS_RULES.md`, `AVAILABILITY.md`, `PRICING_AND_COD.md`, `QUEUE_AND_ASYNC_AI.md`, `SECRETS_AND_TENANCY.md`, `MESSENGER_ADAPTER.md`, `DOMAIN.md`).
- Loaded skills: `engineering-guardian`, `business-analysis`, `architecture-review`.
- No new external web research performed in Phase A (M1 Phase B ADRs will validate `laravel/ai` and frontend routing against the approved domain contracts).

## 9. Test Strategy
- Phase A is design/plan only (zero application code).
- Run governance & baseline checks: `python3 scripts/engineering-os/validate.py`, `python3 scripts/engineering-os/test_validator.py`, `python3 run_fake.py`, `python3 eval/run_eval.py`.
- Confirm both GitHub Actions workflows (`engineering-os.yml` and `ci.yml`) pass green on `m1/phase-a-design`.
- Behavioral & security test specifications for all P01–P08 and multi-shop invariants are planned for M1 Phase B4 (`docs/engineering/GOLDEN_TEST_SPECS.md`).

## 10. Implementation Evidence
- **IMPLEMENTED:** M1 Phase A design & plan package (`M1_PHASE_A_DESIGN.md`, `BUSINESS_RULES.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `HANDOFF.md`) on branch `m1/phase-a-design`. No Phase B broad authoring, no app code, no UI changes.
- **TESTED:** Local governance & baseline checks executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6). Remote GitHub Actions CI (`engineering-os.yml` and `ci.yml`) runs upon push and exact run IDs are reported in handoff.
- **VERIFIED:** Independently reviewed = **No (awaiting Reviewer review of M1 Phase A)**.
- **DEPLOYED:** **No** (`test-sales` and `sales` untouched; `UI changes: No`).

## 11. Open Questions (Topu Approval Required Before M1 Phase B)
1. **D1 (Data retention & Meta/customer data-deletion vs P07 never-delete):** Approve PII anonymization/redaction on verified deletion requests while retaining immutable non-PII order/audit records (no auto-purge by default)?
2. **D2 (Minimal role boundary under P08):** Approve `owner`/`admin` (secrets, channels, policies, pricing, payment confirm, team) vs `staff` (inbox, AI/HUMAN toggle, order confirm/cancel — no secret/channel/pricing mutations), with optional shop-scope seam?
3. **D3 (First-release handoff alerts under P02/P03):** Approve dashboard inbox badge/filter only in first release (email/push/webhook deferred behind domain event)?

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Review & approve M1 Phase A domain model, state transitions, module boundaries, risks, acceptance criteria, and Phase B plan (B1–B5).
- **Topu (Product Owner):** Approve Open Decisions **D1–D3** and authorize **M1 Phase B** (ADRs, critical flows, golden test specs — still zero scaffolding/app code).
