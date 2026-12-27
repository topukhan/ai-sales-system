# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A only authorized**)
- **Current phase:** M1 Phase A revised per Reviewer `APPROVE WITH CHANGES` (locked D1–D3, transition guards, concurrency/idempotency, tenant isolation, webhook safeguards, 7 mandatory safeguards, testable B1–B5 criteria) on `m1/phase-a-design`; **Phase B NOT authorized yet** (**M2 NOT authorized**)
- **Active branch:** `m1/phase-a-design` (branched from `main` at `d5c4ba0`; `main` untouched)
- **Last verified commit:** `1599598` on `m1/phase-a-design` — both GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` `52054574401`, `ci` `52054574384`); `main` verified green at `d5c4ba0` (`51950128439`, `51950128335`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/app/*`, `platform/resources/*`, `platform/database/*`, or `platform/tests/*`; zero deployment; no pull to `test-sales`/`sales`)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26) — APPROVED (#1–#29) & MERGED TO `main` (`abed743` / `d5c4ba0`).**
- **M1 Policy Baseline (`P01–P08`) & Decisions (`D1–D3`) Locked (2026-12-27):**
  - `P01–P08` locked in [BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md), [INTENT.md](INTENT.md), and [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md).
  - `D1` locked: merchant site/DB merchant-owned; secure API exact data; external authoritative; no website ⇒ our DB; no anonymization engine in M1; order cancel-only.
  - `D2` locked: `Owner` full tenant, `Admin` delegated, `Staff` assigned scope (`tenant`/`multi-shop`/`shop`); full RBAC deferred.
  - `D3` locked: inbox handoff indicator + unanswered count + takeover status + timeout/apology status only; no notification center.
- **M1 Phase A Revised Design Package (on `m1/phase-a-design`):** Updated `M1_PHASE_A_DESIGN.md`, `BUSINESS_RULES.md`, `INTENT.md`, `RISKS.md`, `REVIEW_PACKET.md`, and `HANDOFF.md` with explicit transition guards/rejection, pre-send recheck & concurrency/idempotency controls, tenant/scope isolation, webhook safeguards, all 7 mandatory safeguards, and testable B1–B5 exit criteria.

## Active Work
- Submitting revised M1 Phase A (`m1/phase-a-design`) + green CI to **Reviewer** for final Phase A approval and **Phase B authorization**.

## Pending Work (Blocked — Phase B NOT Authorized Yet)
- **M1 Phase B — Detailed ADRs (`0006–0009`), Critical Flows & Golden Test Specs (NOT AUTHORIZED YET):** Blocked until Reviewer approves revised Phase A and authorizes Phase B. *(Architecture/design only — zero scaffolding or app code.)*
- **M2 — Technical Foundation (NOT AUTHORIZED):** Stack finalization after M1 validation, modular monolith scaffold, auth/RBAC, explicit tenant context, MySQL schema, queues, quality/arch CI, golden eval migration, legacy Python retirement.
- **M3+ — Product Implementation (NOT AUTHORIZED):** Incremental backend + screen-by-screen frontend across Website, Messenger, and WhatsApp.

## Blockers
- **M1 Phase B blocked on:** Reviewer final approval of revised Phase A (`REVIEW_PACKET.md` + green CI) and explicit Phase B authorization.

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) and [docs/architecture/M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) §6 (all P0/P1/P2 risks mapped to the 7 mandatory safeguards, concurrency/idempotency locks, D2 scope checks, and webhook verification).

## Repository vs Runtime State
- **Repository state:** `main` untouched at `d5c4ba0` (green CI); `m1/phase-a-design` holds revised M1 Phase A design/plan docs only; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` v1 and legacy Python remain untouched salvage sources.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **Prior Phase A commit (`1599598`) CI:** BOTH SUCCEEDED (`engineering-os` `52054574401`, `ci` `52054574384`).
- **Revised Phase A local checks (executed prior to commit):** `validate.py` PASS (`41 required files, 8 skills`, 0 broken links), `test_validator.py` PASS (`6/6`), `run_fake.py` PASS, `eval/run_eval.py` PASS (`6/6`).
- **Independent review:** Reviewer issued `APPROVE WITH CHANGES` on `1599598`; revised Phase A awaits Reviewer confirmation & Phase B authorization.

## Next Action
1. Push revised Phase A commits on `m1/phase-a-design` and confirm both GitHub Actions CI workflows (`engineering-os.yml`, `ci.yml`) pass green.
2. Submit revised [REVIEW_PACKET.md](REVIEW_PACKET.md) and CI run links to **Reviewer** & **Topu** for Phase A final approval and Phase B authorization.
