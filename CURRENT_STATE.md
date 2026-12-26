# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-26 (Asia/Dhaka)
- **Current milestone:** `M0 — Engineering Operating System First`
- **Current phase:** Reviewer R1–R4 fixes applied on `m0/engineering-os`; awaiting fresh CI run, Reviewer confirmation of R1–R4, and Topu's M0 #29 sign-off (**M1 is NOT yet authorized**)
- **Active branch:** `m0/engineering-os` (branched from `main` at `711f55e`)
- **Last verified commit (CI + local):**
  - **Prior CI-verified branch HEAD:** `11df40a` — **PASSED** all local checks (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6) AND **both** GitHub Actions workflows **SUCCEEDED** (`engineering-os` run `51943079823`, `ci` run `51943079814` incl. 164 platform tests + Vite build + MySQL 8.4 migrate).
  - **Latest R1–R2 fix commit (locally verified):** `efa71fc` (R1 `4a7fc47` + R2 `efa71fc` — `bash -n`, `--dry-run`, unsafe env/path injection rejections, and `--execute` guard refusals all passed).
  - **Current HEAD (this R3/R4 state & packet update):** Updates `CURRENT_STATE.md`, `REVIEW_PACKET.md`, and `docs/project/HANDOFF.md` only; `validate.py`, `test_validator.py`, `run_fake.py`, and `eval/run_eval.py` executed and passed on this final working tree prior to commit; CI executes automatically upon push.
  - **Pre-rebuild preservation baseline:** `711f55e` on `main`, locked under annotated tag `archive/pre-rebuild-v1`.
- **UI changes in M0:** `No` (zero changes to `platform/app/*`, `platform/resources/*`, `platform/database/*`, or `platform/tests/*`; zero deployment)

## Completed Work
- **Read-only repository reconnaissance (2026-12-26):** Complete 22-section audit approved by Topu & Reviewer.
- **Preservation baseline (`archive/pre-rebuild-v1` on `711f55e`):** Annotated tag created, pushed to `origin`, and restorability verified via `git archive` (`SalesConversationService.php` = 1,263 lines intact).
- **Core M0 Engineering OS (`10319e3` -> `11df40a`):** Root constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`), ADR 0005 (superseding ADR 0002), retired `docs/project/PROJECT_STATE.md`, 3-stage workflow, coding/layer standards, 4-tier risk matrix, 12-layer quality strategy, 5 upgraded core skills, primary-source Laravel 13 + Nuno Maduro research, `SALVAGE_INVENTORY.md`, upgraded `validate.py` + `test_validator.py` (6/6 pass), `engineering-os.yml`, fixed `ci.yml` Vite-before-test ordering, and sanitized `tools/prod-cutover.sh`. Both CI workflows **SUCCEEDED** on `11df40a`.
- **Reviewer R1–R4 fixes (`4a7fc47`, `efa71fc`, and this commit):**
  - **R1 (`4a7fc47`):** Reframed Laravel 13, `laravel/ai`, and Nuno Maduro tooling findings as **M0 research recommendations subject to M1/M2 validation** — not locked M2 commitments (`LARAVEL_ECOSYSTEM.md`, `NUNO_MADURO_PRACTICES.md`, `ENGINEERING_PRINCIPLES.md`, `QUALITY_STRATEGY.md`, `ROADMAP.md`).
  - **R2 (`efa71fc`):** Hardened `tools/prod-cutover.sh` with `--dry-run` default, explicit `--execute` + `CONFIRM_PROD_CUTOVER=YES` + interactive confirmation, strict allowlist regex env validation (rejecting path traversal and shell metacharacters), zero unsafe heredoc/`sed` interpolation (root-only `/etc/ai-sales-backup.env` + static single-quoted backup script + Python literal string replacement), explicit DO-NOT-EXECUTE-IN-M0/M1 header, and CI dry-run/validation checks in `engineering-os.yml`.
  - **R3 (this commit):** Clarified prior CI-verified HEAD (`11df40a`, both workflows succeeded) vs R1–R2 fix commit (`efa71fc`) vs current state-update HEAD, confirmed final-commit local validation status, and removed stale `"pushing/CI active"` wording.
  - **R4 (this commit):** Explicitly separated **fresh zero-context subagent check** (same platform, implementer-spawned — PASSED) from **genuinely independent external agent check** (separate session/model — Conditional / pending Reviewer confirmation).

## Active Work
- Verifying both GitHub Actions CI workflows pass green on the updated R1–R4 HEAD of `m0/engineering-os`.
- Awaiting **Reviewer** confirmation of R1–R4 fixes (M0 Criterion #28) and **Topu's** formal M0 completion sign-off (M0 Criterion #29) before merging `m0/engineering-os` into `main`.

## Pending Work (NOT Authorized Yet — Blocked on M0 Sign-Off)
- **M1 — Domain & Architecture Foundation (NOT YET AUTHORIZED):** Architecture and domain design only (no scaffolding). Locked Reviewer guardrails: preserve full Git history, zero production changes without Topu approval, explicit server-side tenant isolation + auth from day one, one shared sales domain across channels, AI never authorizes prices/discounts/orders, Topu owns business rules (resolve the 5 `OPEN` policies in `INTENT.md`).
- **M2 — Technical Foundation:** Stack/package finalization after M1 validation, modular monolith scaffold, auth/RBAC, explicit tenant context, MySQL schema, queues, quality/arch CI, golden eval migration, legacy Python retirement (with Topu approval).
- **M3+ — Product Implementation:** Incremental backend + screen-by-screen frontend across Website, Messenger, and WhatsApp.

## Blockers
- **Merge & M1 start blocked on:**
  1. Green CI on updated R1–R4 HEAD of `m0/engineering-os`
  2. Reviewer confirmation that R1–R4 are satisfied (Criterion #28) and Criterion #26 disposition
  3. Topu's explicit M0 completion sign-off (Criterion #29) and M1 authorization

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) for the full risk register. Top active risks:
- Cross-tenant isolation and missing RBAC in v1 `platform/` (addressed in M1/M2 rebuild; `platform/` untouched during M0).
- Synchronous webhook/AI processing in v1 `platform/` (replaced by queued idempotent ingestion in M1/M2).
- Historical v1 docs under `docs/architecture/` remain for salvage reference; document hierarchy in `AGENTS.md` governs precedence.

## Repository vs Runtime State
- **Repository state:** Branch `m0/engineering-os` holds M0 + Reviewer R1–R4 fixes; `main` untouched at `711f55e`; preservation tag `archive/pre-rebuild-v1` on `origin` at `711f55e`. `platform/` v1 and legacy Python remain read-only salvage sources.
- **Runtime / production state:** External `test-sales` and `sales` servers are untouched by M0. `tools/prod-cutover.sh` is **not executed** in M0 or M1.

## Verification Evidence
- **Preservation tag:** `archive/pre-rebuild-v1` pushed to `origin` (`997b74829c1bd6d57a3e065123f05dbf1599a71f` -> `711f55e`); `git archive` verified restorable.
- **Prior HEAD (`11df40a`) GitHub Actions CI:** **BOTH SUCCEEDED** — `engineering-os` ([run 51943079823](https://github.com/topukhan/ai-sales-system/actions/runs/51943079823)) PASS; `ci` ([run 51943079814](https://github.com/topukhan/ai-sales-system/actions/runs/51943079814)) PASS (164 platform tests + Vite build + MySQL 8.4 migrate).
- **R1–R4 local checks (executed on final tree prior to commit):**
  - `python3 scripts/engineering-os/validate.py` -> **PASSED** (`41 required files, 8 skills`, 0 broken links)
  - `python3 scripts/engineering-os/test_validator.py` -> **PASSED** (`6/6 tests OK`)
  - `tools/prod-cutover.sh` (`bash -n`, `--dry-run`, injection/traversal rejection, `--execute` refusal without `CONFIRM_PROD_CUTOVER=YES` and TTY) -> **PASSED**
  - `python3 run_fake.py` & `python3 eval/run_eval.py` -> **PASSED** (`Validator: OK`, `6/6 passed`)
- **Fresh zero-context subagent check (same platform, implementer-spawned, no chat history):** **PASSED** (audit findings resolved in `e1f9ea5` + `11df40a`).
- **Genuinely independent external agent check (separate session/model):** **Conditional / Pending** (distinct from subagent check per R4; Reviewer independently audited `11df40a` with `CHANGE` verdict for R1–R4).
- **Platform PHPUnit suite (`php artisan test`):** Not executed locally (`platform/vendor` not installed in M0); verified green on GitHub Actions `ci` run `51943079814` (`11df40a`) and re-verified on new HEAD upon push.

## Next Action
1. Push R1–R4 commits on `m0/engineering-os` and confirm both GitHub Actions workflows (`engineering-os.yml` and `ci.yml`) pass green on the new HEAD.
2. Submit updated [REVIEW_PACKET.md](REVIEW_PACKET.md) and new CI run IDs to **Reviewer** for final M0 confirmation.
3. Obtain **Topu's** M0 #29 sign-off before merging `m0/engineering-os` to `main` or starting M1.
