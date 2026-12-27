# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A APPROVED; Phase B AUTHORIZED — Batch B1 submitted**)
- **Current phase:** M1 Phase B — **Batch B1** (`ADR 0006`: Tenancy Hierarchy, Composite Isolation & Scoped Access) authored on `m1/phase-b-design`; **B2–B5 paused until B1 verification/review** (**M2 NOT authorized**)
- **Active branch:** `m1/phase-b-design` (branched from approved `m1/phase-a-design` at `f9b38e1`; `main` untouched at `d5c4ba0`)
- **Last verified commit:** `f9b38e1` on `m1/phase-a-design` — both GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` `52059406574`, `ci` `52059406644`); `main` verified green at `d5c4ba0` (`51950128439`, `51950128335`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/*`, `tools/*`, `.github/*`, or legacy Python; zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26):** APPROVED (#1–#29) & merged to `main` (`abed743` / `d5c4ba0`).
- **M1 Phase A — Policy Baseline (`P01–P08`), Locked Decisions (`D1–D3`), Domain & State Design (`f9b38e1`):** **APPROVED** by Reviewer ChatGPT on 2026-12-27; Phase B authorized (`Start B1, tests before B2`).
- **M1 Phase B1 — Tenancy, Hierarchy & Scoped Access (`ADR 0006`):**
  - Authored [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md): complete 25-table tenant ownership & MySQL 8.x composite `(id, tenant_id)` FK matrix, fail-closed `TenantContext`/`ShopContext` resolution (Dashboard, Widget, Webhooks), unambiguous `D2`/`P08` `Role × Scope × Action` matrix, `TenantAwareJob` worker context reset (`finally`) contract, and 8 mandatory negative test cases (`NT-01`–`NT-08`).
  - Registered `ADR 0006` in [docs/decisions/README.md](docs/decisions/README.md) and synced [docs/product/TENANCY_AND_ROLES.md](docs/product/TENANCY_AND_ROLES.md) with locked `D2`/`P08`.

## Active Work
- Verifying B1 locally + in GitHub Actions CI on `m1/phase-b-design` and submitting B1 [REVIEW_PACKET.md](REVIEW_PACKET.md) + Notion Agent Relay page to Reviewer before starting B2.

## Pending Work (Paused Until B1 Tests + Review Pass)
- **M1 Phase B2:** `ADR 0007` (Customer Identity, `ChannelIdentity`, `AdAttribution`, P05) & `ADR 0008` (Orders/Payments P04/P07, External Sync D1/P06).
- **M1 Phase B3:** `ADR 0009` (Provider-neutral AI, typed slots, P01–P03/D3 handoff, `laravel/ai` & Vue Router/Inertia M1 evaluation).
- **M1 Phase B4:** `docs/architecture/CRITICAL_FLOWS.md` & `docs/engineering/GOLDEN_TEST_SPECS.md` (all 7 mandatory safeguards + 164 v1 test buckets).
- **M1 Phase B5:** Final M1 verification & exit review packet before M2 authorization.
- **M2+ (NOT AUTHORIZED):** Technical foundation & product implementation.

## Blockers
- **M1 Phase B2 paused on:** B1 local/CI tests passing and Reviewer ChatGPT review of B1 (`ADR 0006`).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) and [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md) (cross-tenant/out-of-scope leaks, MySQL 8.x vs SQLite composite FK gap, worker context bleed).

## Repository vs Runtime State
- **Repository state:** `main` untouched at `d5c4ba0`; approved Phase A preserved on `m1/phase-a-design` (`f9b38e1`); B1 design docs on `m1/phase-b-design`; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` v1 and legacy Python untouched.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **Approved Phase A (`f9b38e1`) CI:** BOTH SUCCEEDED (`engineering-os` `52059406574`, `ci` `52059406644`).
- **Phase B1 local checks:** Executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6); GitHub Actions CI run IDs recorded on Agent Relay upon push.
- **Independent review:** Phase A APPROVED; B1 (`ADR 0006`) awaits Reviewer sign-off before B2.

## Next Action
1. Run local checks, push `m1/phase-b-design`, and verify green GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
2. Post concise B1 summary as a new named child page under Notion **Agent Relay** for Reviewer verification before starting B2.
