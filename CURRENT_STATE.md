# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-28
- **Review in progress (supersedes the M2 completion status below):** the from-scratch Opus review of `88ef574` found that several M2 `PASS` items do not hold in behaviour. See [docs/reviews/V2_ARCHITECTURE_REVIEW.md](docs/reviews/V2_ARCHITECTURE_REVIEW.md). Do not merge or deploy M2.10. Next action: Reviewer verdict on that report, then node R0. Not independently reviewed.
- **Current milestone:** `M2 — Technical Foundation` (**Nodes 2.1–2.9 APPROVED; Node 2.10 Final Release Readiness submitted**)
- **Current phase:** M2 Node **2.10 — Final Integration & Release Readiness** (M1->M2 complete traceability matrix across `ADR 0006`–`0009` + `P01`–`P08` + `D1`–`D3`, resolution/verification plans for all 4 release conditions — live external APIs, v1 coexist/cutover, Topu local UI review, Redis/prod config — dedicated M2 deployment/migration/queue/rollback runbook, `.env.example` M2 keys & automated config-safety check, PASS/BLOCKED release checklist, and Topu owner decisions) on `m2/node-2-10-release-readiness`; **Merge to `main`, staging deploy, and M3 paused until Reviewer approves M2.10 and Topu signs off**
- **Active branch:** `m2/node-2-10-release-readiness` (branched from approved `m2/node-2-9-release-gate` `7e38a61`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `7e38a61` on `m2/node-2-9-release-gate` (`engineering-os` `52091009617`, `ci` `52091009959` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero UI changes in M2.10, zero secrets, zero production deploy, zero auto-cutover; `test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Nodes 2.1–2.9:** ALL APPROVED (`b724f40`, `d5eac82`, `3c38477`, `29453c3`, `307a2d7`, `e3852fb`, `d53026b`, `dd7ed50`, `7e38a61`).
- **M2 Node 2.10 — Final Integration & Release Readiness (`m2/node-2-10-release-readiness`):**
  - Authored [docs/project/M2_RELEASE_READINESS.md](docs/project/M2_RELEASE_READINESS.md): complete M1->M2 traceability matrix (`ADR 0006`–`0009`, `P01`–`P08`, `D1`–`D3`, 46 golden specs), live external API verification plan (zero exposed credentials), v1 coexist/cutover/rollback strategy, Topu local UI review gate, Redis/prod config verification, `PASS`/`BLOCKED` release-readiness checklist, and Topu owner decisions.
  - Authored [docs/operations/M2_DEPLOYMENT_AND_ROLLBACK_RUNBOOK.md](docs/operations/M2_DEPLOYMENT_AND_ROLLBACK_RUNBOOK.md): step-by-step backup, hardened `.env` & Redis setup (`php8.3-redis` + DB 0/1 split), 25-table migration, `systemd` queue worker & `P03` scheduler supervision, post-deploy smoke checks, and instant rollback procedures.
  - Updated `platform/.env.example` with blank secret-free M2 webhook, Redis cache DB, daily log retention, and secure session keys; added automated prod/Redis/env config safety test to `platform/tests/M2/ReleaseGateArchitectureAndParityTest.php`.

## Active Work
- Completing M2.10 verification (Pint, `ReleaseGateArchitectureAndParityTest` on MySQL 8.4, v1 `164/164`, Engineering OS validator/evals), pushing `m2/node-2-10-release-readiness`, confirming green GitHub Actions CI (`39/39` M2 MySQL 8.4 + `164/164` v1), and submitting M2.10 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until M2.10 Reviewer Approval & Topu Sign-Off)
- **M2 Milestone Exit:** Reviewer M2.10 approval -> Topu milestone sign-off -> PR/merge M2 into `main` -> staging provisioning & live API verification -> M3.

## Blockers
- **Merge / Staging / Production paused on:** M2.10 Reviewer approval + Topu decisions listed in [docs/project/M2_RELEASE_READINESS.md](docs/project/M2_RELEASE_READINESS.md) §4 (live credentials on staging VPS, v1->M2 data strategy, Topu local UI design pass, SMTP/backups/alerts/cutover window).

## Known Risks
See [docs/project/M2_RELEASE_READINESS.md](docs/project/M2_RELEASE_READINESS.md) §2–§4 (`php8.3-redis` + `redis-server` must be provisioned on VPS before switching `CACHE_STORE`/`QUEUE_CONNECTION` to `redis`; live Gemini/Meta/WhatsApp APIs require staging-only credential verification; live outbound Graph transport is M3 scope behind `OutboundReplySender`).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1–M2.9 approved; M2.10 release-readiness package on `m2/node-2-10-release-readiness`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.10 local checks:** Pint `--test`, real MySQL 8.4 `ReleaseGateArchitectureAndParityTest` (`4/4` tests incl. prod/Redis/env safety), v1 `164/164` PHPUnit, `bash -n tools/prod-cutover.sh`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `39/39` M2 MySQL 8.4 CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1–M2.9 APPROVED; M2.10 awaits Reviewer approval & Topu milestone sign-off.

## Next Action
1. Confirm MySQL 8.4 M2.10 tests + v1 `164/164` + Pint + validator pass, push `m2/node-2-10-release-readiness`, and verify green GitHub Actions CI (`39/39` M2 MySQL 8.4).
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.10 final Reviewer approval (and flag Topu decisions cleanly).
