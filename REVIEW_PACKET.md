# Review Packet (`REVIEW_PACKET.md`) — M1 Phase A (Revised per Reviewer APPROVE WITH CHANGES)

> **Purpose:** Self-contained revised M1 Phase A review packet for **Reviewer (Architecture Authority)** and **Topu (Product Owner)**. Incorporates locked **D1–D3**, explicit transition guards, concurrency/idempotency controls, tenant/scope isolation, webhook safeguards, all 7 mandatory safeguards, and testable B1–B5 exit criteria. **Phase B is NOT authorized yet.** Zero app code, zero scaffolding, zero UI changes, zero deployment.

## 1. Objective
Close all changes requested in Reviewer's **`PHASE A — APPROVE WITH CHANGES`** verdict on branch `m1/phase-a-design` (branched from `main` `d5c4ba0`; prior Phase A commit `1599598` CI-verified green) so Reviewer can grant final Phase A approval and authorize **M1 Phase B**.

## 2. Business Context (Locked `P01–P08` + Locked `D1–D3`)
- **Locked Policy Baseline (`P01–P08`):** Refund merchant-policy only else handoff / AI never approves (P01); unknown→`HUMAN`, admin controls `AI`/`HUMAN`, `HUMAN` blocks AI (P02); configurable handoff timeout minutes, 1 idempotent apology, no auto-return to `AI` (P03); AI never verifies payment, claim/screenshot ≠ verified, order `PENDING`, admin confirms, minimal config (P04); normalized phone primary + conversation ID, tenant-scoped, duplicate = warning not rejection (P05); external merchant system authoritative if integrated else ours, verified webhook, idempotent, stale-event protection (P06); order never delete, cancel only (P07); scoped RBAC-ready, full RBAC deferred (P08).
- **Locked Decisions (`D1–D3`, 2026-12-27):**
  - **D1:** Merchant site/DB is merchant-owned; exact data via secure API with external system authoritative; no website ⇒ our DB authoritative; **no anonymization engine in M1**; order cancel-only.
  - **D2:** `Owner` = full tenant; `Admin` = delegated; `Staff` = assigned scope (`tenant` / `multi-shop` / `shop`); full RBAC deferred.
  - **D3:** Inbox shows **handoff indicator + unanswered count + takeover status + timeout/apology status ONLY**; **no notification center**.

## 3. Requirements & All 7 Mandatory Safeguards
Every safeguard below is explicitly specified in [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md), [BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md), and [RISKS.md](docs/project/RISKS.md):
1. **`HUMAN` blocks AI:** Inbound messages in `HUMAN` mode never call AI or send AI replies.
2. **Recheck before send:** Async AI worker acquires `lockForUpdate` on `conversations` right before persisting/sending and aborts (`SKIPPED_HUMAN_TAKEOVER` / `SKIPPED_CLOSED`) if handling switched to `HUMAN` or conversation closed while AI was generating.
3. **Timeout no auto-AI:** P03 timeout sends at most 1 idempotent apology (`handoff_apology:{conv}:{ep}`) under `lockForUpdate` and **never** auto-returns `HUMAN -> AI`.
4. **Payment claim ≠ verified:** Customer screenshot/trx claim records `OrderPaymentSubmission(SUBMITTED)` only; order stays `PENDING` until Owner/Admin confirms.
5. **Idempotent webhooks:** DB unique dedup keys on channel & external sync `webhook_events` prevent duplicate messages, AI replies, orders, or stock updates.
6. **Stale event no overwrite:** External sync acquires `lockForUpdate` and checks monotonic `source_version` / `occurred_at`; older/equal events never overwrite fresher data (`IGNORED_STALE` + audit).
7. **Invalid transition reject:** Explicit allowlist matrices across Conversation, Order, Payment, Webhook, and External Sync reject disallowed transitions atomically (`422` / audited rejection); zero `DELETE` path on orders.

## 4. Proposed Changes (Revised M1 Phase A on `m1/phase-a-design`)
- **Prior Phase A commits (CI PASS on `1599598`: `engineering-os` `52054574401`, `ci` `52054574384`):**
  1. `db13c57` — `M1 Phase A: lock P01-P08 policy baseline, domain model, state transitions, and plan`
  2. `1599598` — `M1 Phase A: update CURRENT_STATE.md, REVIEW_PACKET.md, and HANDOFF.md for Phase A review`
- **This Phase A revision (addressing Reviewer `APPROVE WITH CHANGES`):**
  - [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) — Locked D1–D3, explicit transition guards & invalid-transition rejection across all 4 state machines, concurrency/idempotency + pre-send recheck, D2 scoped tenant/shop isolation, webhook security safeguards, 7 mandatory safeguards checklist, and testable B1–B5 exit criteria.
  - [docs/product/BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md) — Locked D1–D3 alongside P01–P08; zero open blockers remaining for M1.
  - [INTENT.md](INTENT.md) — Synced §8 with locked D1–D3.
  - [docs/project/RISKS.md](docs/project/RISKS.md) — Updated risk register with all P0/P1/P2 M1 concurrency, webhook, transition-guard, and policy safeguards.
  - [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), [docs/project/HANDOFF.md](docs/project/HANDOFF.md) — Updated state, review packet, and handoff log.

## 5. Affected Modules
- Documentation & architecture design only (`docs/architecture/`, `docs/product/`, `docs/project/`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`).
- **Untouched:** `main` (`d5c4ba0`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, and legacy Python code. **Phase B has NOT started.**

## 6. Architectural Implications
- **D1 authority cleanliness:** Single normalized `Catalog`/`Availability` contract serves both `EXTERNAL_API` (merchant-owned site/DB exact data via secure API) and `INTERNAL` (our DB when merchant has no website), without introducing an unapproved anonymization subsystem in M1.
- **D2 scope enforcement:** `tenant_memberships(role, scope_type)` + `membership_shop_scopes` enforces `Owner` (full tenant), `Admin` (delegated), and `Staff` (assigned `tenant`/`multi_shop`/`shop` scope) via Policies while deferring custom RBAC UI.
- **D3 minimal inbox surface:** Exposes handoff indicator, unanswered count, takeover status, and timeout/apology status strictly inside the inbox view without building a notification center.
- **Testable Phase B gates (B1–B5):** Every Phase B batch now has concrete verifiable exit criteria in [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) §5 (covering composite FKs, Role×Scope matrix, allowlist transition matrices, stale-drop proof, pre-send recheck race, `laravel/ai` & Vue Router/Inertia validation, and Given/When/Then golden specs for all 7 safeguards).

## 7. Risks
Full register in [docs/project/RISKS.md](docs/project/RISKS.md) and [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) §6:
- **P0:** Cross-tenant/out-of-scope shop leaks (HTTP/webhook/job); AI refund/HUMAN/payment-verification leaks; forged/unverified webhook mutations.
- **P1:** P03 timeout race/duplicate apologies/auto-AI; P06 stale external sync overwrites; invalid state transitions; P05 silent customer auto-merge or order rejection; channel adapter divergence.
- **P2:** Supply-chain/skill script hygiene; accidental `prod-cutover.sh` execution; Meta/WhatsApp API changes.

## 8. Research References
- Grounded in M0 constitution & research (`AGENTS.md`, `INTENT.md`, `LARAVEL_ECOSYSTEM.md`, `NUNO_MADURO_PRACTICES.md`, `SALVAGE_INVENTORY.md`, `AVAILABILITY.md`, `PRICING_AND_COD.md`, `MESSENGER_ADAPTER.md`, `SECRETS_AND_TENANCY.md`, `QUEUE_AND_ASYNC_AI.md`) plus Reviewer's locked `P01–P08` and `D1–D3` decisions.

## 9. Test Strategy
- Phase A is design/plan only (no app code).
- Local governance & baseline eval verification: `validate.py`, `test_validator.py` (6/6 incl. 5 malformed fixtures), `run_fake.py`, `eval/run_eval.py` (6/6).
- Remote GitHub Actions CI: `engineering-os.yml` and `ci.yml` on `m1/phase-a-design`.
- Full Given/When/Then golden test specifications covering all 7 safeguards, P01–P08, D1–D3, and multi-shop/cross-tenant denial will be authored in Phase B4 once Phase B is authorized.

## 10. Implementation Evidence
- **IMPLEMENTED:** Revised M1 Phase A design, locked D1–D3, updated `BUSINESS_RULES.md`, `INTENT.md`, `RISKS.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, and `HANDOFF.md` on `m1/phase-a-design`. Zero Phase B authoring, zero app code, zero UI changes.
- **TESTED:** Prior `1599598` CI PASS (`engineering-os` `52054574401`, `ci` `52054574384`). Local checks on this revised Phase A tree executed and passed prior to commit (`validate.py` PASS, `test_validator.py` 6/6 PASS, `run_fake.py` PASS, `eval/run_eval.py` 6/6 PASS); remote CI runs automatically upon push and exact run IDs are reported in handoff.
- **VERIFIED:** Reviewer issued `APPROVE WITH CHANGES` on `1599598`; **this revised Phase A packet awaits Reviewer final approval**.
- **DEPLOYED:** **No** (`test-sales` and `sales` untouched; `UI changes: No`).

## 11. Open Questions
- None blocking M1 (`P01–P08` and `D1–D3` are all locked).

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Confirm revised Phase A satisfies all requested changes (D1–D3, transition guards, concurrency/idempotency, tenant isolation, webhook safeguards, 7 safeguards, testable B1–B5 exit criteria) and authorize **M1 Phase B**.
- **Topu (Product Owner):** Confirm Phase B authorization (architecture/ADRs/flows/golden specs only — still zero scaffolding/app code).
