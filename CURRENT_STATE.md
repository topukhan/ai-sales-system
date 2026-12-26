# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-26 (Asia/Dhaka)
- **Current milestone:** `M0 — Engineering Operating System First`
- **Current phase:** Reviewer approved R1–R4 and Criteria #1–#27; final #28 state-sync complete on `m0/engineering-os`; awaiting Reviewer final confirmation (#28) and Topu's M0 #29 sign-off (**M1 is NOT yet authorized**)
- **Active branch:** `m0/engineering-os` (branched from `main` at `711f55e`)
- **Last verified commit:** `ac3217e` — **BOTH** GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` [run 51945833599](https://github.com/topukhan/ai-sales-system/actions/runs/51945833599) PASS; `ci` [run 51945833586](https://github.com/topukhan/ai-sales-system/actions/runs/51945833586) PASS incl. 164 platform tests + Vite build + MySQL 8.4 migrate) and all local checks passed. *(This final state-sync commit updates `CURRENT_STATE.md`, `REVIEW_PACKET.md`, and `docs/project/HANDOFF.md` only and passed local validation prior to commit; pre-rebuild baseline `711f55e` remains locked under tag `archive/pre-rebuild-v1`.)*
- **UI changes in M0:** `No` (zero changes to `platform/app/*`, `platform/resources/*`, `platform/database/*`, or `platform/tests/*`; zero deployment)

## Completed Work
- **Read-only repository reconnaissance (2026-12-26):** Complete 22-section audit approved by Topu & Reviewer.
- **Preservation baseline (`archive/pre-rebuild-v1` on `711f55e`):** Annotated tag created, pushed to `origin`, and restorability verified via `git archive` (`SalesConversationService.php` = 1,263 lines intact).
- **Core M0 Engineering OS (`10319e3` -> `11df40a`):** Root constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`), ADR 0005 (superseding ADR 0002), retired `docs/project/PROJECT_STATE.md`, 3-stage workflow, coding/layer standards, 4-tier risk matrix, 12-layer quality strategy, 5 upgraded core skills, primary-source Laravel 13 + Nuno Maduro research, `SALVAGE_INVENTORY.md`, upgraded `validate.py` + `test_validator.py` (6/6 pass), `engineering-os.yml`, fixed `ci.yml` Vite-before-test ordering, and env-parameterized `tools/prod-cutover.sh`. Both CI workflows **SUCCEEDED** on `11df40a` (`51943079823`, `51943079814`).
- **Reviewer R1–R4 fixes (`4a7fc47`, `efa71fc`, `ac3217e`) — APPROVED by Reviewer:**
  - **R1 (`4a7fc47`):** Reframed Laravel 13, `laravel/ai`, and Nuno Maduro tooling evaluations strictly as M0 research recommendations subject to M1/M2 validation (not M2 commitments).
  - **R2 (`efa71fc`):** Hardened `tools/prod-cutover.sh` (`--dry-run` default, explicit `--execute` + `CONFIRM_PROD_CUTOVER=YES` + interactive TTY confirmation, strict allowlist env validation, zero unsafe heredoc/`sed` interpolation, DO-NOT-EXECUTE-IN-M0/M1 guard, CI dry-run/validation checks).
  - **R3 & R4 (`ac3217e` + this final sync):** Clarified commit/CI verification state, recorded green CI results on `ac3217e` (`51945833599` & `51945833586`), and explicitly separated implementer-spawned fresh zero-context subagent check (PASSED) from genuinely independent external agent review (ChatGPT Reviewer — Criteria #26 and #27 APPROVED).

## Active Work
- None (all M0 implementation and Reviewer R1–R4 + #28 documentation updates are complete). Awaiting Reviewer final confirmation (#28) and Topu's M0 sign-off (#29) before merge to `main`.

## Pending Work (NOT Authorized Yet — Blocked on M0 Sign-Off)
- **M1 — Domain & Architecture Foundation (NOT YET AUTHORIZED):** Architecture and domain design only (no scaffolding). Locked Reviewer guardrails: preserve full Git history, zero production changes without Topu approval, explicit server-side tenant isolation + auth from day one, one shared sales domain across channels, AI never authorizes prices/discounts/orders, Topu owns business rules (resolve the 5 `OPEN` policies in `INTENT.md`).
- **M2 — Technical Foundation:** Stack/package finalization after M1 validation, modular monolith scaffold, auth/RBAC, explicit tenant context, MySQL schema, queues, quality/arch CI, golden eval migration, legacy Python retirement (with Topu approval).
- **M3+ — Product Implementation:** Incremental backend + screen-by-screen frontend across Website, Messenger, and WhatsApp.

## Blockers
- **Merge & M1 start blocked on:**
  1. Reviewer final confirmation of #28
  2. Topu's explicit M0 completion sign-off (#29), merge approval, and M1 authorization

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) for the full risk register. Top active risks:
- Cross-tenant isolation and missing RBAC in v1 `platform/` (addressed in M1/M2 rebuild; `platform/` untouched during M0).
- Synchronous webhook/AI processing in v1 `platform/` (replaced by queued idempotent ingestion in M1/M2).
- Historical v1 docs under `docs/architecture/` remain for salvage reference; document hierarchy in `AGENTS.md` governs precedence.

## Repository vs Runtime State
- **Repository state:** Branch `m0/engineering-os` holds complete M0 + Reviewer-approved R1–R4 + #28 state sync; `main` untouched at `711f55e`; preservation tag `archive/pre-rebuild-v1` on `origin` at `711f55e`. `platform/` v1 and legacy Python remain read-only salvage sources.
- **Runtime / production state:** External `test-sales` and `sales` servers are untouched by M0. `tools/prod-cutover.sh` is **not executed** in M0 or M1.

## Verification Evidence
- **Preservation tag:** `archive/pre-rebuild-v1` pushed to `origin` (`997b74829c1bd6d57a3e065123f05dbf1599a71f` -> `711f55e`); `git archive` verified restorable.
- **Verified GitHub Actions CI on `ac3217e` — BOTH SUCCEEDED:**
  - `engineering-os` ([run 51945833599](https://github.com/topukhan/ai-sales-system/actions/runs/51945833599)): **PASS** (`validate.py`, `test_validator.py` 6/6, `prod-cutover.sh` syntax, `--dry-run`, shell-injection rejection, `--execute` guard refusal)
  - `ci` ([run 51945833586](https://github.com/topukhan/ai-sales-system/actions/runs/51945833586)): **PASS** (`validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py` 6/6, `composer install`, `npm ci && npm run build`, `php artisan test` 164/164, MySQL 8.4 `migrate:fresh --force`)
- **Prior GitHub Actions CI on `11df40a` — BOTH SUCCEEDED:** `engineering-os` (`51943079823`), `ci` (`51943079814`).
- **Local checks on final state-sync tree (executed prior to commit):**
  - `python3 scripts/engineering-os/validate.py` -> **PASSED** (`41 required files, 8 skills`, 0 broken links)
  - `python3 scripts/engineering-os/test_validator.py` -> **PASSED** (`6/6 tests OK`)
  - `python3 run_fake.py` & `python3 eval/run_eval.py` -> **PASSED** (`Validator: OK`, `6/6 passed`)
- **Onboarding & independent review status:**
  - **Fresh zero-context subagent check (same platform, implementer-spawned, zero chat history):** **PASSED**.
  - **Independent Architecture Reviewer (ChatGPT, separate external session):** R1–R4 and Criteria #1–#27 **APPROVED**; final #28 confirmation pending on this final HEAD.
- **Not tested locally:** `platform/` PHPUnit suite (`platform/vendor` not installed in M0; verified green in GitHub Actions `ci` run `51945833586`).

## Next Action
1. Deliver final HEAD commit hash and green GitHub Actions CI links to **Topu** and **Reviewer** for #28 final confirmation.
2. Obtain **Topu's** M0 #29 completion sign-off and explicit merge approval before merging `m0/engineering-os` into `main` or authorizing M1.
