# Review Packet (`REVIEW_PACKET.md`) — M1 Phase B5 & M1 Exit Review

> **Status:** M1 Phase A & B1–B4 **APPROVED** (`ADR 0006–0009` Accepted, kept intact); **B5 complete** (`channel integration, keep B1-B4 intact, tests+CI evidence, then M1 review`). Submitting **B5 + Complete M1 Exit Package** on `m1/phase-b-design`. Zero app code, zero migrations, zero UI changes, zero deploy. **M2 NOT authorized.**

## 1. Objective
Deliver M1 Phase B5 (3-channel thin adapter integration flows, unified 46-test golden/negative specification + 164 v1 salvage test map, and M1 stack validation) while keeping B1–B4 intact, and close **M1 — Domain & Architecture Foundation** for Reviewer approval and Topu sign-off.

## 2. Business Context
- Locked Policy Baseline `P01–P08` & Locked Decisions `D1–D3` in [BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md) and [INTENT.md](INTENT.md).
- Locked hierarchy `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Facebook Messenger, WhatsApp sharing one sales core).

## 3. Requirements & M1 Exit Acceptance Checklist ([M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) §7)
| # | M1 Criterion | Status | Evidence |
|---:|---|---|---|
| 1 | Phase A approved & Phase B authorized | **Approved (Reviewer)** | `f9b38e1` APPROVED; B1–B4 APPROVED (`d0890f2`, `4feabae`, `dc3edbf`, `a3da069`) |
| 2 | `P01–P08` & `D1–D3` consistent, zero contradictions | **Ready for M1 Review** | `INTENT.md`, `BUSINESS_RULES.md`, `TENANCY_AND_ROLES.md`, `ADR 0006–0009` |
| 3 | All 7 mandatory safeguards codified in ADRs, flows & tests | **Ready for M1 Review** | [GOLDEN_TEST_SPECS.md](docs/engineering/GOLDEN_TEST_SPECS.md) §2 (46 deterministic tests: `NT` 8, `CH` 10, `PA` 10, `OS` 10, `CI` 8) |
| 4 | B1–B5 exit criteria & M1 stack evaluation (`laravel/ai`, Inertia/Vue) | **Ready for M1 Review** | `ADR 0006–0009` + [CRITICAL_FLOWS.md](docs/architecture/CRITICAL_FLOWS.md) §3 + 164 v1 test buckets mapped |
| 5 | Local checks + CI green; zero app/UI/prod changes | **Ready for M1 Review** | `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval` (6/6), `git diff main --stat`, CI on pushed HEAD |
| 6 | Independent Reviewer M1 approval & Topu M1 sign-off | **Pending** | Awaits Reviewer ChatGPT M1 verdict + Topu sign-off before M2 |

## 4. Proposed Changes (B5 + Flow C fix on `m1/phase-b-design` on top of approved B1–B4 `a3da069`)
- **Added / Fixed:** [docs/architecture/CRITICAL_FLOWS.md](docs/architecture/CRITICAL_FLOWS.md) (Website/Messenger/WhatsApp thin adapter table, end-to-end sequences preserving B1–B4, **Flow C fixed**: `source_version` strictly authoritative whenever available, `occurred_at` used ONLY if no version, timestamp skew never rejects a higher version; M1 stack evaluation), [docs/engineering/GOLDEN_TEST_SPECS.md](docs/engineering/GOLDEN_TEST_SPECS.md) (`CI-01`–`CI-08`, 7-safeguard traceability, 164 v1 + 6 Python eval salvage map).
- **Updated:** [docs/decisions/0009-orders-identity-payments-and-external-sync.md](docs/decisions/0009-orders-identity-payments-and-external-sync.md) (`Accepted` only — B1–B4 decisions 100% intact), [docs/decisions/README.md](docs/decisions/README.md), [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), [docs/project/HANDOFF.md](docs/project/HANDOFF.md).

## 5. Affected Modules
- Design, ADR, and governance docs only (`docs/architecture/`, `docs/decisions/`, `docs/engineering/`, `docs/product/`, `docs/project/`, root `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`).
- **Untouched throughout M1:** `main` (`d5c4ba0`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, legacy Python code.

## 6. Architectural Implications
- Unifies Website, Messenger, and WhatsApp through one `InboundChannelMessageDTO -> SalesConversationOrchestrator -> OrderService -> OutboundChannelAdapter` pipeline with zero adapter-level business logic.
- Closes M0 R1 cleanly: `laravel/ai` vs thin HTTP client stays swappable behind `AiGatewayContract` (`ADR 0008`) for an M2 spike; Inertia.js v2 + Vue 3 + strict TS recommended for Merchant Dashboard with standalone minimal Widget JS.

## 7. Risks
- Meta/WhatsApp 24h window expiry (`CI-06`) and MySQL 8.x composite FK enforcement (`NT-08`) must be verified in M2 CI against real MySQL 8.x containers.
- `laravel/ai` runtime per-merchant BYOK key switching must pass an M2 spike before adoption; fallback is a thin `Http` client adapter behind `AiGatewayContract`.

## 8. Research References
- Grounded in M0 research (`LARAVEL_ECOSYSTEM.md`, `NUNO_MADURO_PRACTICES.md`, `SALVAGE_INVENTORY.md`), approved Phase A (`M1_PHASE_A_DESIGN.md`), and accepted `ADR 0006–0009`.

## 9. Test Strategy
- M1 verification: `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6), `git diff main --stat`, and GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
- M2/M3 executable gate: all 46 deterministic specs in `GOLDEN_TEST_SPECS.md` + migrated 164 v1 behavioral buckets & 6 Bangla/Banglish evals.

## 10. Implementation Evidence
- **Implemented:** Complete M1 Phase A + B1–B5 design package (`ADR 0006–0009`, `CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`, synced docs) on `m1/phase-b-design`. B1–B4 intact.
- **Tests written:** 46 deterministic behavioral/negative test specs across `ADR 0006–0009` and `GOLDEN_TEST_SPECS.md` (no app code in M1).
- **Tests executed & passed (local prior to commit):** `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6).
- **Tests failed:** `0`.
- **Not tested locally:** `platform/` PHPUnit suite (untouched in M1; verified green in GitHub Actions `ci.yml` on push).
- **Independently reviewed:** Phase A & B1–B4 APPROVED; B5 & overall M1 Exit await Reviewer ChatGPT final approval.
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M1 exit (`P01–P08` & `D1–D3` locked; `laravel/ai` vs thin HTTP adapter deferred cleanly to M2 spike behind `AiGatewayContract`).

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve B5 (`CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`) and grant **M1 Final Approval**.
- **Topu (Product Owner):** Grant **M1 Exit Sign-Off**, authorize merge of `m1/phase-b-design` into `main`, and explicitly authorize **M2 — Technical Foundation** when ready.
