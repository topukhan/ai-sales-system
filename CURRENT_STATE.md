# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-26 (Asia/Dhaka)
- **Current milestone:** `M0 — Engineering Operating System First` (**COMPLETED & APPROVED #1–#29**)
- **Current phase:** M0 merged into `main` (`abed743`); idle between milestones — **M1 is NOT authorized yet**
- **Active branch:** `main` (`m0/engineering-os` at `0879004` merged into `main` via `abed743`)
- **Last verified commit:** `0879004` (merged into `main` at `abed743`) — **BOTH** GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` [run 51948080659](https://github.com/topukhan/ai-sales-system/actions/runs/51948080659) PASS; `ci` [run 51948080639](https://github.com/topukhan/ai-sales-system/actions/runs/51948080639) PASS incl. 164 platform tests + Vite build + MySQL 8.4 migrate). *(Pre-rebuild baseline `711f55e` remains locked under tag `archive/pre-rebuild-v1` with full Git history preserved.)*
- **UI changes in M0:** `No` (zero changes to `platform/app/*`, `platform/resources/*`, `platform/database/*`, or `platform/tests/*`; zero deployment; no pull to `test-sales`/`sales`)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26) — APPROVED & MERGED TO `main` (`abed743`):**
  - Read-only 22-section repository reconnaissance approved by Topu & Reviewer.
  - Full Git history preserved; annotated tag `archive/pre-rebuild-v1` on `711f55e` pushed to `origin` and verified restorable via `git archive`.
  - Root constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`), ADR 0005 (superseding ADR 0002), and retirement of `docs/project/PROJECT_STATE.md`.
  - Upgraded 3-stage workflow, coding/layer standards, 4-tier risk matrix, 12-layer quality strategy, 5 core portable skills in `.agents/skills/`, primary-source Laravel 13 + Nuno Maduro research recommendations (subject to M1/M2 validation), and `SALVAGE_INVENTORY.md`.
  - Upgraded `scripts/engineering-os/validate.py`, added `scripts/engineering-os/test_validator.py` (6/6 tests incl. 5 malformed fixtures), added `.github/workflows/engineering-os.yml`, fixed `.github/workflows/ci.yml` Vite-before-test build order, and hardened `tools/prod-cutover.sh` (`--dry-run` default, explicit confirmation, strict env allowlists, zero unsafe interpolation, DO-NOT-EXECUTE-IN-M0/M1 guard).
  - Independent Reviewer **APPROVED Criteria #1–#28** (including R1–R4); Topu gave **#29 sign-off** and approved merge of `m0/engineering-os` (`0879004`) into `main` (`abed743`).

## Active Work
- None. M0 is complete and merged to `main`. Waiting for Topu's explicit authorization before starting M1.

## Pending Work (NOT Authorized Yet — Blocked on Explicit Topu M1 Authorization)
- **M1 — Domain & Architecture Foundation (NOT AUTHORIZED YET):** Architecture and domain design only (no scaffolding). Locked Reviewer guardrails: preserve full Git history & salvage baseline, zero production changes without Topu approval, explicit server-side tenant isolation + auth from day one, one shared sales domain across Website/Messenger/WhatsApp, AI never authorizes prices/discounts/orders, Topu owns business rules (resolve the 5 `OPEN` policies in [INTENT.md](INTENT.md) §8), and validate M0 stack/SDK recommendations before M2 commitment.
- **M2 — Technical Foundation:** Stack/package finalization after M1 validation, modular monolith scaffold, auth/RBAC, explicit tenant context, MySQL schema, queues, quality/arch CI, golden eval migration, legacy Python retirement (with Topu approval).
- **M3+ — Product Implementation:** Incremental backend + screen-by-screen frontend across Website, Messenger, and WhatsApp.

## Blockers
- **M1 start blocked on:** Explicit **Topu authorization** to begin M1 (and M1 resolution of the 5 `OPEN` business policies in `INTENT.md` §8).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) for the full risk register. Top active risks:
- Cross-tenant isolation and missing RBAC in v1 `platform/` (addressed in M1/M2 rebuild; `platform/` untouched during M0).
- Synchronous webhook/AI processing in v1 `platform/` (replaced by queued idempotent ingestion in M1/M2).
- Historical v1 docs under `docs/architecture/` remain for salvage reference; document hierarchy in `AGENTS.md` governs precedence.

## Repository vs Runtime State
- **Repository state:** `main` includes the complete approved M0 Engineering OS (`abed743` + this post-merge state commit); preservation tag `archive/pre-rebuild-v1` preserved on `origin` at `711f55e`; full Git history intact. `platform/` v1 and legacy Python remain read-only salvage sources.
- **Runtime / production state:** External `test-sales` and `sales` servers are untouched. No deployment or pull performed. `tools/prod-cutover.sh` is **not executed** in M0 or M1.

## Verification Evidence
- **Preservation tag:** `archive/pre-rebuild-v1` intact locally and on `origin` (`711f55e`); `git archive` verified restorable.
- **Merged M0 branch (`0879004`) GitHub Actions CI — BOTH SUCCEEDED:**
  - `engineering-os` ([run 51948080659](https://github.com/topukhan/ai-sales-system/actions/runs/51948080659)): **PASS**
  - `ci` ([run 51948080639](https://github.com/topukhan/ai-sales-system/actions/runs/51948080639)): **PASS** (`validate` + `platform` 164/164 PHPUnit tests + Vite build + MySQL 8.4 `migrate:fresh --force`)
- **Post-merge `main` local checks (executed prior to commit & push):**
  - `python3 scripts/engineering-os/validate.py` -> **PASSED** (`41 required files, 8 skills`, 0 broken links)
  - `python3 scripts/engineering-os/test_validator.py` -> **PASSED** (`6/6 tests OK`)
  - `tools/prod-cutover.sh` (`bash -n`, `--dry-run`, invalid-env rejection, `--execute` refusal) -> **PASSED**
  - `python3 run_fake.py` & `python3 eval/run_eval.py` -> **PASSED** (`Validator: OK`, `6/6 passed`)
- **Review & Approval:** Independent Reviewer **APPROVED #1–#28**; Topu **APPROVED #29** and authorized merge to `main`.
- **Not tested locally:** `platform/` PHPUnit suite (`platform/vendor` not installed in M0; verified green in GitHub Actions `ci` on `0879004` and re-verified on `main` upon push).

## Next Action
Wait for **Topu's explicit authorization** to start **M1 — Domain & Architecture Foundation** (beginning with resolving the 5 `OPEN` business policies in [INTENT.md](INTENT.md) §8). Do not scaffold application code or touch production.
