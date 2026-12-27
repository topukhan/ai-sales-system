# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Node 2.1 APPROVED; Node 2.2 submitted**)
- **Current phase:** M2 Node **2.2 — Database Schema & Models** (25 tables per `ADR 0006–0009`, MySQL 8.x composite `(id, tenant_id)` FKs, 25 modular Eloquent models across 7 modules, MySQL 8.4 integration tests proving `NT-08` & clean migrate/rollback, `m2-mysql` CI job) on `m2/node-2-2-schema`; **Node 2.3 paused until Reviewer approves 2.2**
- **Active branch:** `m2/node-2-2-schema` (branched from approved `m2/node-2-1-inventory` `b724f40`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `b724f40` on `m2/node-2-1-inventory` (`engineering-os` `52070392871`, `ci` `52070392839`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero auth/business logic changes, zero UI changes, zero secrets, zero deployment; v1 `platform/` tables/controllers/tests untouched)

## Completed Work
- **M0 (2026-12-26):** APPROVED (#1–#29) & merged to `main`.
- **M1 (2026-12-27):** APPROVED & merged to `main` (`PR #1` -> `c5cfc0a`; `ADR 0006–0009`, `CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`).
- **M2 Node 2.1 (`b724f40`, CI PASS `52070392871` & `52070392839`):** APPROVED (`docs/project/M2_IMPLEMENTATION_INVENTORY.md`).
- **M2 Node 2.2 — Database Schema & Models (`m2/node-2-2-schema`):**
  - 7 modular migrations in `platform/database/migrations/m2/` creating all **25 tables** per `ADR 0006–0009` with MySQL 8.x composite `(id, tenant_id)` / `(shop_id, tenant_id)` / `(tenant_id, user_id)` FKs, unique dedup keys, non-unique `customers(tenant_id, normalized_phone)` (`P05`), `ON DELETE RESTRICT` on `order_items` (`P07`), and clean reverse `down()` rollbacks.
  - 25 modular Eloquent models in `platform/app/Domain/{Tenancy,Catalog,Channels,Customers,Conversations,Orders,Audit}/Models/` with `encrypted` casts + `$hidden` on all credential fields and zero business/auth logic.
  - Dedicated `platform/phpunit.m2.xml` + `platform/tests/M2/DatabaseSchemaIsolationTest.php` enforcing real MySQL >= 8.0 (`NT-08` 17 cross-tenant composite FK rejections w/ MySQL 1452, unique dedup keys w/ MySQL 1062 + P05 duplicate phone, P07 `ON DELETE RESTRICT` w/ MySQL 1451, credential encryption/hidden serialization, clean rollback + re-migrate).
  - Added `m2-mysql` job in `.github/workflows/ci.yml` running Pint + MySQL 8.4 migrate/rollback/remigrate + `phpunit.m2.xml` (existing `validate` and v1 `platform` 164-test jobs untouched).

## Active Work
- Verifying M2.2 on local MySQL 8.4 + Pint + Engineering OS validator + GitHub Actions CI (`engineering-os`, `ci` incl. `m2-mysql`) and submitting on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.2)
- **M2.3:** Auth, fail-closed `TenantContext`/`ShopContext`, D2 Policies, `TenantAwareJob` middleware (`NT-01`–`NT-07`).
- **M2.4–M2.10:** Merchant sync, queued webhooks/channels, D3 inbox, AI+handoff, orders/payments, full tests/CI, M2 final review.

## Blockers
- **M2.3 paused on:** Reviewer approval of M2.2 (migrations, models, MySQL 8.4 `NT-08` tests, clean rollback, green CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (`platform/database/migrations/m2/` coexists cleanly with v1 migrations until M2.9 cutover so all 164 v1 tests remain green throughout M2.2–M2.8).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1 approved at `b724f40`; M2.2 schema/models/MySQL tests/CI on `m2/node-2-2-schema`; `archive/pre-rebuild-v1` intact at `711f55e`; v1 `platform/` code/migrations untouched.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.2 local checks:** Pint `--test`, real local MySQL 8.4 Docker migrate + rollback + remigrate + `phpunit.m2.xml`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1 APPROVED; M2.2 awaits Reviewer approval before M2.3.

## Next Action
1. Confirm local MySQL 8.4 PHPUnit + Pint + validator pass, push `m2/node-2-2-schema`, and verify green GitHub Actions CI (`engineering-os`, `ci` incl. `m2-mysql` + `platform`).
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.2 review.
