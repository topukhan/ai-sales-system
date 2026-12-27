# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Authorized — Node 2.1 only**)
- **Current phase:** M2 Node **2.1 — Audit & Implementation Inventory** (`docs/project/M2_IMPLEMENTATION_INVENTORY.md`) authored on `m2/node-2-1-inventory` from `main` (`c5cfc0a`); **Node 2.2 paused until Reviewer approves 2.1**
- **Active branch:** `m2/node-2-1-inventory` (branched from merged M1 `main` at `c5cfc0a`; `main` untouched)
- **Last verified commit:** `c5cfc0a` on `main` (M1 PR #1 merged by Topu; `a3bf816` CI PASS `52068070216` & `52068070302`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/*`, `tools/*`, `.github/*`, or legacy Python; zero business logic; zero architecture changes; zero secrets; zero deployment)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26):** APPROVED (#1–#29) & merged to `main` (`abed743` / `d5c4ba0`).
- **M1 — Domain & Architecture Foundation (2026-12-27):** APPROVED by Reviewer & signed off + merged by Topu (`PR #1` -> `main` `c5cfc0a`; `ADR 0006–0009` Accepted, `CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`).
- **M2 Node 2.1 — Audit & Implementation Inventory (`m2/node-2-1-inventory`):**
  - Audited `platform/` at `main` (`c5cfc0a`): Laravel `^13.17` / PHP `^8.3` / PHPUnit `^12.5` / Vue `^3.5` / Vite `^8` / Tailwind `^4`, 43 app files (flat v1 layout; 0 `Domain`/`Application`/`Infra`/`Jobs`), 17 migrations (11 custom tables), 8 JS/Vue + 9 Blade files, 27 PHPUnit files (164 tests, SQLite-only in CI), 6 Python evals.
  - Authored [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md): requirements-vs-existing map across `ADR 0006–0009`, `CRITICAL_FLOWS.md`, and `GOLDEN_TEST_SPECS.md`, prioritized P0–P2 gaps/risks, and M2.2–M2.10 gate matrix.

## Active Work
- Verifying M2.1 locally + in GitHub Actions CI on `m2/node-2-1-inventory` and submitting commit + inventory on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Each Node Reviewer-Approved Before Next)
- **M2.2:** Schema & models (25 tables, MySQL 8.x composite FKs, `NT-08`) — **paused until 2.1 approved**.
- **M2.3:** Auth, fail-closed `TenantContext`/`ShopContext`, D2 Policies, `TenantAwareJob` middleware (`NT-01`–`NT-07`).
- **M2.4:** Merchant integration (`ProductSource` `EXTERNAL_API`/`INTERNAL`, HMAC sync, Flow C stale guard, `OS-06`–`OS-09`).
- **M2.5:** Queued webhooks/HMAC/dedup across Website, Messenger, WhatsApp (`CI-01`–`CI-08`).
- **M2.6:** D3 minimal inbox (`CH-09`, `CH-10`).
- **M2.7:** AI + handoff core (`AiGatewayContract`, `laravel/ai` spike, `CH-01`–`CH-08`, `PA-01`–`PA-10`).
- **M2.8:** Orders & payments (`OS-01`–`OS-05`, `OS-10`).
- **M2.9:** Full 46 M1 tests + v1 parity + MySQL 8.4 CI + Pint/Larastan + 6 eval migration.
- **M2.10:** M2 final review & sign-off.

## Blockers
- **M2.2 paused on:** Reviewer approval of M2.1 (`M2_IMPLEMENTATION_INVENTORY.md` + green CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 and [docs/project/RISKS.md](docs/project/RISKS.md) (top P0s: SQLite-only test CI hiding MySQL 8.x composite FK bugs, missing D2 Role×Shop Policies on 8+ controllers, synchronous webhook/AI execution lacking pre-send recheck).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a` (M1 merged); M2.1 inventory on `m2/node-2-1-inventory`; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` untouched in M2.1.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M1 `main` (`c5cfc0a`):** Merged from CI-green `a3bf816` (`engineering-os` `52068070216`, `ci` `52068070302`).
- **M2.1 local checks:** Executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6); GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1 awaits Reviewer approval before M2.2.

## Next Action
1. Run local checks, push `m2/node-2-1-inventory`, and verify green GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History with commit hash & `M2_IMPLEMENTATION_INVENTORY.md` summary.
