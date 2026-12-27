# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A only authorized**)
- **Current phase:** M1 Phase A design & implementation plan complete on branch `m1/phase-a-design`; **Phase B broad M1 authoring NOT started** (awaiting Reviewer review of Phase A plan + Topu approval of open decisions D1–D3; **M2 NOT authorized**)
- **Active branch:** `m1/phase-a-design` (branched from `main` at `d5c4ba0`; `main` untouched)
- **Last verified commit:** `d5c4ba0` on `main` (M0 completed, approved #1–#29, both GitHub Actions CI workflows green: `engineering-os` `51950128439`, `ci` `51950128335`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`)
- **UI / App / Prod changes:** `No` (zero changes to `platform/app/*`, `platform/resources/*`, `platform/database/*`, `platform/tests/*`; zero deployment; no pull to `test-sales`/`sales`)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26) — APPROVED (#1–#29) & MERGED TO `main` (`abed743` / `d5c4ba0`):** Full governance constitution, 5 core skills, primary-source Laravel 13 + Nuno Maduro research recommendations, salvage inventory, validator + malformed-fixture tests, green CI, hardened `tools/prod-cutover.sh`, preserved history & tag `archive/pre-rebuild-v1`.
- **M1 Policy Baseline Locked (`P01–P08`, 2026-12-27):** Locked across [docs/product/BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md), [INTENT.md](INTENT.md), and [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md).
- **M1 Phase A Design Package (on `m1/phase-a-design`):** Authored concise M1 Domain Model (`TENANT -> MULTIPLE SHOPS -> CHANNELS`, 7 bounded modules, explicit tenant isolation), State Transitions (Conversation/Handoff/Timeout, Order/Payment, Webhook/Delivery, External Sync), staged M1 Phase B implementation plan, prioritized risks, open decisions D1–D3, M1 acceptance criteria, and [REVIEW_PACKET.md](REVIEW_PACKET.md).

## Active Work
- Presenting M1 Phase A (`m1/phase-a-design`) to **Reviewer** for architecture/plan review and to **Topu** for approval of open decisions **D1–D3** before starting M1 Phase B.

## Pending Work (Blocked Until Phase A Plan Review + Topu D1–D3 Approval)
- **M1 Phase B — Detailed ADRs, Flows & Golden Test Specs (NOT STARTED):** ADRs `0006–0009` (incl. M1 validation of `laravel/ai` and Vue Router vs Inertia), `docs/architecture/CRITICAL_FLOWS.md`, `docs/engineering/GOLDEN_TEST_SPECS.md`. *(Architecture/design only — zero Laravel scaffolding or app code.)*
- **M2 — Technical Foundation (NOT AUTHORIZED):** Stack finalization, modular monolith scaffold, auth/RBAC, explicit tenant context, MySQL schema, queues, Pest/Pint/Larastan/Arch CI, golden eval migration, legacy Python retirement (with Topu approval).
- **M3+ — Product Implementation (NOT AUTHORIZED):** Incremental backend + screen-by-screen frontend across Website, Messenger, and WhatsApp.

## Blockers
- **M1 Phase B blocked on:**
  1. **Reviewer** review/approval of M1 Phase A plan, domain model, state transitions, and risks ([M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) + [REVIEW_PACKET.md](REVIEW_PACKET.md)).
  2. **Topu** approval of open decisions **D1–D3** (data deletion vs P07, minimal P08 role boundary, first-release handoff alert channel).

## Known Risks
See [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) §5 and [docs/project/RISKS.md](docs/project/RISKS.md):
- **P0:** Cross-tenant/cross-shop leak across HTTP/webhooks/queued jobs; AI approving refunds (P01), replying in `HUMAN` mode (P02), or verifying payment screenshots (P04).
- **P1:** Duplicate handoff timeout apologies or silent auto-return to AI (P03); out-of-order external inventory webhooks overwriting fresher state (P06); silent auto-merge or order rejection on duplicate phone (P05); Website/Messenger/WhatsApp pipeline divergence.
- **P2:** P07 (order never delete) vs Meta/GDPR customer data-deletion requests (open decision D1).

## Repository vs Runtime State
- **Repository state:** `main` at `d5c4ba0` (green CI); `m1/phase-a-design` holds M1 Phase A design/plan docs only; `archive/pre-rebuild-v1` preserved at `711f55e`; `platform/` v1 and legacy Python remain untouched read-only salvage sources.
- **Runtime / production state:** External `test-sales` and `sales` servers are untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M0 `main` baseline (`d5c4ba0`):** Both CI workflows **SUCCEEDED** (`engineering-os` `51950128439`, `ci` `51950128335`).
- **M1 Phase A (`m1/phase-a-design`) local checks:** Executed prior to commit & push (`validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`); remote CI runs automatically upon branch push and will be reported with exact run IDs.
- **Independent review:** Not yet reviewed (awaiting Reviewer response to M1 Phase A `REVIEW_PACKET.md`).

## Next Action
1. Push `m1/phase-a-design` and verify both GitHub Actions workflows (`engineering-os.yml`, `ci.yml`) pass green.
2. Submit [REVIEW_PACKET.md](REVIEW_PACKET.md) and [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) to **Reviewer** (plan/domain review) and **Topu** (D1–D3 approval).
3. Wait for explicit Reviewer + Topu approval before starting M1 Phase B.
