# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Node 2.1 & 2.2 APPROVED; Node 2.3 submitted**)
- **Current phase:** M2 Node **2.3 — Auth, Roles & Tenant/Shop Isolation** (`Owner`/`Admin`/`Staff` per D2, default-deny `Role×Shop` Policies, removed `User::currentMerchant()` `first()` fallback + fail-closed `EnsureCurrentMerchant`, fail-closed `ResolveTenantContext`/`ResolveShopContext`, `EnsureJobTenantContext` worker `finally` reset, thin protected M2 controllers, MySQL 8.4 `NT-01`–`NT-07` + IDOR integration tests) on `m2/node-2-3-auth-roles`; **Node 2.4 paused until Reviewer approves 2.3**
- **Active branch:** `m2/node-2-3-auth-roles` (branched from approved `m2/node-2-2-schema` `d5eac82`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `d5eac82` on `m2/node-2-2-schema` (`engineering-os` `52071634118`, `ci` `52071634084` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero UI changes, zero secrets, zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Node 2.1 (`b724f40`):** APPROVED (`docs/project/M2_IMPLEMENTATION_INVENTORY.md`).
- **M2 Node 2.2 (`d5eac82`, CI PASS `52071634118` & `52071634084`):** APPROVED (25 tables, 25 modular models, MySQL 8.4 `NT-08` & rollback tests).
- **M2 Node 2.3 — Auth, Roles & Tenant/Shop Isolation (`m2/node-2-3-auth-roles`):**
  - Removed implicit `first()` fallback from `User::currentMerchant()` (returns `null` unless `session('current_merchant_id')` matches a verified membership) + added fail-closed `EnsureCurrentMerchant` middleware (`403`) on v1 merchant routes; updated legacy v1 feature tests to pass explicit `current_merchant_id` session (`TenancyIsolationTest` & `SecurityAuditTest` now assert `403` fail-closed on missing/tampered session).
  - Implemented immutable fail-closed `TenantContext`, `ShopContext`, `ContextStore`, `Role`, `ScopeType`, `M2Action`, `JobTenantContext`, `TenantAwareJob`, and `EnsureJobTenantContext` (`finally` clear + entity mismatch abort/audit).
  - Implemented fail-closed `ResolveTenantContext` (`401`/`403`, zero `first()` fallback, ignores client `tenant_id`) & `ResolveShopContext` (`404` on cross-tenant/out-of-scope shop, zero implicit first-shop).
  - Implemented default-deny `RoleScopeAuthorizer` & `M2Policy` + registered Gates in `AppServiceProvider` + 4 thin protected controllers (`TenantController`, `TeamMembershipController`, `ShopAccessController`, `ShopOperationsController`) + `platform/routes/m2.php`.
  - Authored MySQL 8.4 `platform/tests/M2/AuthRoleIsolationTest.php` proving `NT-01`–`NT-07`, `Owner`/`Admin`/`Staff` (`tenant`/`multi_shop`/`shop`), cross-shop IDOR `404`, client `tenant_id`/`shop_id` tampering rejection, `P07` `405` on order `DELETE`, and worker `finally` context reset.

## Active Work
- Running local MySQL 8.4 PHPUnit (`DatabaseSchemaIsolationTest` + `AuthRoleIsolationTest`), v1 164-test PHPUnit suite, Pint, validator, and GitHub Actions CI, then submitting M2.3 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.3)
- **M2.4:** Merchant integration (`ProductSource` `EXTERNAL_API`/`INTERNAL`, HMAC sync, Flow C stale guard, `OS-06`–`OS-09`).
- **M2.5–M2.10:** Queued webhooks/channels, D3 inbox, AI+handoff, orders/payments, full tests/CI, M2 final review.

## Blockers
- **M2.4 paused on:** Reviewer approval of M2.3 (auth/roles/policies/middleware/controllers/MySQL 8.4 tests/CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (remaining M2.4–M2.8 nodes build on this locked `ContextStore` + `RoleScopeAuthorizer` + `EnsureJobTenantContext` foundation).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1 & M2.2 approved; M2.3 auth/roles/policies/controllers/tests on `m2/node-2-3-auth-roles`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.3 local checks:** Full MySQL 8.4 `phpunit.m2.xml` (`DatabaseSchemaIsolationTest` + `AuthRoleIsolationTest`), full v1 164-test PHPUnit suite (with fail-closed `currentMerchant()`), Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1 & M2.2 APPROVED; M2.3 awaits Reviewer approval before M2.4.

## Next Action
1. Confirm local MySQL 8.4 + v1 164-test + Pint + validator pass, push `m2/node-2-3-auth-roles`, and verify green GitHub Actions CI.
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.3 review.
