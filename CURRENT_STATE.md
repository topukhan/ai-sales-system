# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Nodes 2.1, 2.2 & 2.3 APPROVED; Node 2.4 submitted**)
- **Current phase:** M2 Node **2.4 — Merchant Integration** (`ProductSource` abstraction, D1/P06 merchant-authoritative external HTTPS API vs internal DB for no-website merchants, tenant-scoped encrypted credentials/config, Flow C stale-event guard, timeout/retry/malformed fail-closed, authoritative AI/Order catalog read seam, MySQL 8.4 integration tests) on `m2/node-2-4-merchant-integration`; **Node 2.5 paused until Reviewer approves 2.4**
- **Active branch:** `m2/node-2-4-merchant-integration` (branched from approved `m2/node-2-3-auth-roles` `3c38477`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `3c38477` on `m2/node-2-3-auth-roles` (`engineering-os` `52077172199`, `ci` `52077172114` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero UI changes, zero secrets, zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Node 2.1 (`b724f40`):** APPROVED (`docs/project/M2_IMPLEMENTATION_INVENTORY.md`).
- **M2 Node 2.2 (`d5eac82`, CI PASS `52071634118` & `52071634084`):** APPROVED (25 tables, 25 modular models, MySQL 8.4 `NT-08` & rollback tests).
- **M2 Node 2.3 (`3c38477`, CI PASS `52077172199` & `52077172114`):** APPROVED (removed `User::currentMerchant()` `first()` fallback + `EnsureCurrentMerchant`, fail-closed `TenantContext`/`ShopContext`, D2 `RoleScopeAuthorizer`/`M2Policy`, `EnsureJobTenantContext`, 4 protected controllers, `NT-01`–`NT-07` MySQL 8.4 tests).
- **M2 Node 2.4 — Merchant Integration (`m2/node-2-4-merchant-integration`):**
  - Added Domain contracts/DTOs/enums/exceptions/services in `platform/app/Domain/Catalog/`: `ProductSourceAdapter`, `ProductSourceResolver`, `AuthorityMode` (`internal`, `external_api`), `AvailabilityStatus` (`in_stock`, `low_stock`, `out_of_stock` + `fromCount()`), `NormalizedCatalogItem`, `SyncOutcome`, `StaleEventGuard` (Flow C: `source_version` strictly authoritative whenever available; clock skew never rejects a higher version; `occurred_at` ONLY when unversioned; unversioned never overwrites versioned), and fail-closed exceptions (`ProductSourceUnavailableException`, `ExternalAuthorityViolationException`, `InvalidCatalogPayloadException`).
  - Added Infrastructure adapters in `platform/app/Infrastructure/Catalog/`: `CatalogPayloadNormalizer` (strict validation, zero fabricated defaults), `InternalProductSourceAdapter` (no-website merchants use our DB scoped by `(tenant_id, shop_id)`, fails closed on unknown), `HttpExternalProductSourceAdapter` (strict `https://`, encrypted Bearer token header, bounded timeout/retry on transient 5xx/connection errors, immediate fail-closed on 4xx/malformed payload, sanitized `audit_logs(sync.fetch_failed)` with zero token/body), and `ProductSourceAdapterResolver` (bound to `ProductSourceResolver` in `AppServiceProvider`).
  - Added Application services in `platform/app/Application/Catalog/`: `CatalogSyncService` (`applyExternalUpdate` under `DB::transaction` + `lockForUpdate` + `StaleEventGuard` + `409` on `internal`/inactive; `pullFromExternalSource`; `updateManualAvailability` blocking `external_api` with `422` and keeping `stock_count = null` on `internal`) and `AuthoritativeCatalogQueryService` (AI/Order read seam: strict `(tenant_id, shop_id)`, returns `null` on unknown/inactive/cross-tenant, live-refreshes expired `external_api` or fails closed `ProductSourceUnavailableException`).
  - Added thin protected `ProductSourceController` + 5 routes inside `ResolveShopContext` in `platform/routes/m2.php` (masked `has_api_token`/`has_webhook_secret`, `url:https` validation, D2 Gate enforcement).
  - Authored MySQL 8.4 `platform/tests/M2/MerchantIntegrationTest.php` + extended `m2-mysql` Pint CI gate in `.github/workflows/ci.yml` to cover `app/Application` and `app/Infrastructure`.

## Active Work
- Completing M2.4 final verification, pushing `m2/node-2-4-merchant-integration`, confirming green GitHub Actions CI (`engineering-os` & `ci` incl. `m2-mysql` + `platform`), and submitting M2.4 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.4)
- **M2.5:** Queued webhooks, HMAC signature verification, replay/dedup idempotency, channel adapters.
- **M2.6–M2.10:** D3 inbox, AI+handoff, orders/payments, full tests/CI, M2 final review.

## Blockers
- **M2.5 paused on:** Reviewer approval of M2.4 (merchant integration interfaces/adapters/sync/query/MySQL 8.4 tests/CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (external webhook HMAC/dedup ingestion is M2.5 and calls `CatalogSyncService::applyExternalUpdate()`).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1–M2.3 approved; M2.4 merchant integration on `m2/node-2-4-merchant-integration`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.4 local checks:** Full MySQL 8.4 `phpunit.m2.xml` (`17/17`, `266` assertions across `DatabaseSchemaIsolationTest`, `AuthRoleIsolationTest`, `MerchantIntegrationTest`), re-verified `MerchantIntegrationTest` after edge-case hardening, v1 `164/164` PHPUnit suite, Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1–M2.3 APPROVED; M2.4 awaits Reviewer approval before M2.5.

## Next Action
1. Confirm post-hardening `MerchantIntegrationTest` + v1 PHPUnit + Pint + validator pass, push `m2/node-2-4-merchant-integration`, and verify green GitHub Actions CI.
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.4 review.
