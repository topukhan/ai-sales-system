# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.3 (Auth, Roles & Tenant/Shop Isolation)

> **Status:** M2.1 & M2.2 **APPROVED** (`d5eac82`); **M2.3 AUTHORIZED** (`Owner/Admin/Staff per D2, Role×Shop policies, remove currentMerchant first() fallback, tenant/shop isolation every protected controller, default-deny, prevent cross-shop IDOR, auth tests + MySQL-backed isolation.`). **M2.4 NOT started.**

## 1. Objective
Implement fail-closed server-side `TenantContext`/`ShopContext`, D2 `Owner`/`Admin`/`Staff` (`tenant`/`multi_shop`/`shop`) default-deny Policies, `EnsureJobTenantContext` worker middleware, thin protected M2 controllers preventing cross-tenant & cross-shop IDOR, remove `User::currentMerchant()` `first()` fallback, and verify `NT-01`–`NT-07` on real MySQL 8.4.

## 2. Business Context
- Enforces `ADR 0006`, `D2`/`P08` (scoped `Owner`/`Admin`/`Staff`; full RBAC deferred), `P04` (`Owner`/`Admin` payment verify; `Staff` `403`), and `P07` (`DELETE` order `405`).

## 3. Requirements (Reviewer M2.3 Checklist)
1. **Remove `currentMerchant()` `first()` fallback:** `User::currentMerchant()` returns `null` unless `session('current_merchant_id')` matches a verified membership; `EnsureCurrentMerchant` middleware fails closed (`403`) on v1 merchant routes.
2. **Fail-closed `TenantContext` & `ShopContext`:** `ResolveTenantContext` reads server session `m2_tenant_id` ONLY (zero `first()` fallback, ignores client `tenant_id`, clears `ContextStore` in `finally`); `ResolveShopContext` resolves `{shop}` strictly in `tenant_id` & `allowedShopIds` (`404` on mismatch — zero implicit first-shop).
3. **Default-deny `Role × Shop` Policies (`D2`):** `RoleScopeAuthorizer` + `M2Policy` + registered `Gate` abilities enforce exact `ADR 0006` §3 matrix; unknown abilities default-deny (`false`); `Admin` blocked (`403`) from deleting tenant or creating/modifying `Owner`; `Staff` blocked (`403`) on secrets, channels, sources, policies, catalog writes, payment verify, team, audit, shop CRUD.
4. **Prevent cross-shop & cross-tenant IDOR on every protected controller:** `TenantController`, `TeamMembershipController`, `ShopAccessController`, `ShopOperationsController` bind every nested lookup to `(tenant_id, shop_id)` (`404` on cross-tenant/sibling-shop IDs; `405` on `DELETE` order).
5. **Worker tenant safety (`NT-07`):** `EnsureJobTenantContext` validates shop & target entity ownership, audits `job.tenant_mismatch` & aborts with zero mutation on mismatch, and clears `ContextStore` in `finally`.

## 4. Proposed Changes (`m2/node-2-3-auth-roles` from `d5eac82`)
- **Fail-closed v1 fix:** `platform/app/Models/User.php`, `platform/app/Http/Middleware/EnsureCurrentMerchant.php`, `platform/routes/web.php`, explicit `actingAsMerchant` in legacy v1 tests + fail-closed assertions in `TenancyIsolationTest` & `SecurityAuditTest`.
- **M2 Tenancy Context, Auth & Job Middleware:** `platform/app/Domain/Tenancy/{Enums,Context,Exceptions,Authorization,Policies,Jobs}/**`, `platform/app/Http/Middleware/M2/{ResolveTenantContext,ResolveShopContext}.php`, `platform/app/Providers/AppServiceProvider.php`.
- **Protected Controllers & Routes:** `platform/app/Http/Controllers/M2/{TenantController,TeamMembershipController,ShopAccessController,ShopOperationsController}.php`, `platform/routes/m2.php`.
- **MySQL 8.4 Tests & CI:** `platform/tests/M2/AuthRoleIsolationTest.php`, `.github/workflows/ci.yml` (extended Pint gate).

## 5. Affected Modules
- `Tenancy` authorization/context/job middleware, `Http/Middleware/M2`, `Http/Controllers/M2`, `routes/m2.php`, `User::currentMerchant()` + `EnsureCurrentMerchant`, `tests/M2/AuthRoleIsolationTest.php`, and state/handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), M2.2 25-table migrations/models, v1 business logic/views, `tools/*`, legacy Python.

## 6. Architectural Implications
- Eliminates implicit tenant/shop fallback across both v1 and M2; guarantees zero cross-shop IDOR and zero worker context bleed for M2.4–M2.8.

## 7. Risks
- Any future M2.4–M2.8 controller MUST sit inside `ResolveTenantContext` (and `ResolveShopContext` for shop routes) and invoke `Gate::authorize(...)` -> enforced by M2.9 architecture/route audit tests.

## 8. Research References
- Implemented strictly from accepted `ADR 0006` (`NT-01`–`NT-07`), `ADR 0009` (`P04`/`P07`), and `M2_IMPLEMENTATION_INVENTORY.md`.

## 9. Test Strategy
- Real MySQL 8.4 (`phpunit.m2.xml`): `DatabaseSchemaIsolationTest` (`NT-08`) + `AuthRoleIsolationTest` (`NT-01`–`NT-07`, `Owner`/`Admin`/`Staff`×`tenant`/`multi_shop`/`shop`, cross-shop IDOR `404`, tampering, `405` delete, worker `finally`).
- Legacy v1 regression (`phpunit.xml`): all 164 v1 PHPUnit tests pass with `first()` fallback removed + explicit fail-closed assertions.
- Style & governance: Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** Fail-closed `User::currentMerchant()`, `EnsureCurrentMerchant`, M2 context/middleware/authorizer/policies/job middleware, 4 protected M2 controllers, `routes/m2.php`, and MySQL 8.4 `AuthRoleIsolationTest`.
- **Tests written:** `platform/tests/M2/AuthRoleIsolationTest.php` (6 MySQL 8.4 integration tests covering `NT-01`–`NT-07` + multi-shop/tenant/invalid-scope edge cases) + fail-closed updates in `TenancyIsolationTest` & `SecurityAuditTest`.
- **Tests executed & passed:** Local MySQL 8.4 `phpunit.m2.xml` + v1 164-test PHPUnit suite + Pint + validator + eval executed before push; exact local & CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Merchant external sync / webhooks / AI / inbox / orders business flows (deferred to M2.4–M2.8).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.4).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.3.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.3 (policies, middleware, controllers, MySQL 8.4 auth/IDOR tests, green CI) and authorize **M2.4**.
