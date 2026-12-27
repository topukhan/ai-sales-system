# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.4 (Merchant Integration)

> **Status:** M2.1, M2.2 & M2.3 **APPROVED** (`3c38477`); **M2.4 AUTHORIZED** (`ProductSource abstraction, merchant-authoritative product/inventory, external secure API, no-website merchants use our DB, tenant-scoped credentials/config, validate + reject stale, timeout/retry/failure, AI never invents product/price/stock/order, tenant-isolation+adapter tests. D1 mandatory, credentials never in logs/client, no fabricated fallback, fail closed, preserve P01-P08/ADRs, no secrets.`). **M2.5 NOT started.**

## 1. Objective
Implement the `ProductSource` abstraction enforcing D1/P06 (merchant site/API authoritative for `external_api`; our DB authoritative for `internal` no-website merchants), strict HTTPS + encrypted tenant-scoped credentials, Flow C stale-event guard, bounded timeout/retry/malformed fail-closed behavior, an authoritative catalog read seam so AI/Orders never invent products/prices/stock, and MySQL 8.4 adapter + tenant-isolation tests.

## 2. Business Context
- Enforces `D1` & `P06` (`ADR 0009` §4, `CRITICAL_FLOWS.md` Flow C): merchant website/DB remains merchant-owned and authoritative; no-website merchants operate natively on our DB without fabricating inventory counts.

## 3. Requirements (Reviewer M2.4 Checklist)
1. **`ProductSource` abstraction & dependency boundary:** Domain contracts (`ProductSourceAdapter`, `ProductSourceResolver`), DTOs (`NormalizedCatalogItem`, `SyncOutcome`), enums (`AuthorityMode`, `AvailabilityStatus`), and exceptions in `Domain/Catalog`; Infrastructure adapters (`InternalProductSourceAdapter`, `HttpExternalProductSourceAdapter`, `ProductSourceAdapterResolver`, `CatalogPayloadNormalizer`) bound via `AppServiceProvider`.
2. **D1/P06 authority enforcement (`OS-06`):** `external_api` sources block manual dashboard availability/price overrides (`422`); `internal` (and inactive) sources reject external sync/pull (`409` + `sync.rejected_internal_mode` audit); `internal` manual updates store `source_type = status` with `stock_count = null` (never fabricating counts).
3. **Secure external API & tenant-scoped credentials:** `ProductSourceController::updateSource` enforces `url:https` validation, stores encrypted `api_token`/`webhook_secret` via Laravel `encrypted` casts + `$hidden`, and returns only masked `has_api_token`/`has_webhook_secret` booleans (never raw tokens in HTTP responses or `audit_logs`). `HttpExternalProductSourceAdapter` rejects non-HTTPS/missing tokens and authenticates via `Authorization: Bearer` header.
4. **Validate & reject stale (`OS-09`, Flow C):** `CatalogPayloadNormalizer` rejects missing/invalid `external_product_id`, `name`, negative `price`, missing availability, or malformed version/timestamp with zero defaults. `StaleEventGuard` under `DB::transaction` + `lockForUpdate` treats `source_version` as strictly authoritative whenever available (clock skew never rejects a higher version), falls back to `occurred_at` ONLY when unversioned, never lets unversioned overwrite versioned, and audits `sync.stale_ignored`.
5. **Timeout / retry / failure & zero-invention read seam:** `HttpExternalProductSourceAdapter` retries bounded transient 5xx/connection errors, fails closed immediately on 4xx/malformed payloads with sanitized `audit_logs(sync.fetch_failed)` (zero token/body). `AuthoritativeCatalogQueryService` scopes strictly to `(tenant_id, shop_id)`, returns `null` on unknown/inactive/cross-tenant/live-deactivated products, and live-refreshes expired `external_api` items or fails closed (`503` / `ProductSourceUnavailableException`) with zero stale/fabricated fallback.

## 4. Proposed Changes (`m2/node-2-4-merchant-integration` from `3c38477`)
- **Domain (`platform/app/Domain/Catalog/`):** `Contracts/{ProductSourceAdapter,ProductSourceResolver}.php`, `DTOs/{NormalizedCatalogItem,SyncOutcome}.php`, `Enums/{AuthorityMode,AvailabilityStatus}.php`, `Exceptions/{ExternalAuthorityViolationException,InvalidCatalogPayloadException,ProductSourceUnavailableException}.php`, `Services/StaleEventGuard.php`.
- **Infrastructure (`platform/app/Infrastructure/Catalog/`):** `CatalogPayloadNormalizer.php`, `InternalProductSourceAdapter.php`, `HttpExternalProductSourceAdapter.php`, `ProductSourceAdapterResolver.php`, plus container binding in `platform/app/Providers/AppServiceProvider.php`.
- **Application & HTTP:** `platform/app/Application/Catalog/{CatalogSyncService,AuthoritativeCatalogQueryService}.php`, `platform/app/Http/Controllers/M2/ProductSourceController.php`, `platform/routes/m2.php`.
- **Tests & CI:** `platform/tests/M2/MerchantIntegrationTest.php`, `.github/workflows/ci.yml` (Pint gate extended to `app/Application` & `app/Infrastructure`).

## 5. Affected Modules
- `Catalog` (Domain/Application/Infrastructure), `Http/Controllers/M2/ProductSourceController`, `routes/m2.php`, `AppServiceProvider`, `tests/M2/MerchantIntegrationTest`, `.github/workflows/ci.yml`, and state/handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), M2.2 25-table migrations/models, M2.3 auth/policies/controllers, v1 code/views, `tools/*`, legacy Python.

## 6. Architectural Implications
- Clean `Controller -> Application -> Domain <- Infrastructure` boundary ready for M2.5 webhook ingestion (which will verify HMAC/dedup and delegate directly to `CatalogSyncService::applyExternalUpdate()`) and M2.7/M2.8 AI & Order layers (which will read strictly through `AuthoritativeCatalogQueryService`).

## 7. Risks
- External webhook signature verification (`X-Hub-Signature-256` / merchant HMAC) and dedup ledger belong to M2.5 and are intentionally excluded from M2.4; authenticated merchant endpoints in M2.4 remain protected by `ResolveTenantContext` + `ResolveShopContext` + D2 `Gate::authorize`.

## 8. Research References
- Implemented strictly from accepted `ADR 0006`, `ADR 0009` (`D1`/`P06`, `OS-06`, `OS-09`), and `docs/architecture/CRITICAL_FLOWS.md` Flow C.

## 9. Test Strategy
- Real MySQL 8.4 (`phpunit.m2.xml`): `DatabaseSchemaIsolationTest` + `AuthRoleIsolationTest` + `MerchantIntegrationTest` (D1 internal/409, D1 external/422/HTTPS/masked creds, Flow C stale + clock skew + unversioned fallback, retry/timeout/malformed fail-closed w/ zero secret leaks, authoritative query + live-deactivation + inactive-source 409 + cross-tenant 404 + Staff 403/404).
- Legacy v1 regression (`phpunit.xml`): all 164 v1 PHPUnit tests pass.
- Style & governance: Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** `Domain/Catalog` contracts/DTOs/enums/exceptions/`StaleEventGuard`, `Infrastructure/Catalog` adapters/normalizer/resolver, `Application/Catalog` sync + authoritative query services, `ProductSourceController`, `routes/m2.php`, `AppServiceProvider` binding, `MerchantIntegrationTest`, CI Pint update.
- **Tests written:** `platform/tests/M2/MerchantIntegrationTest.php` (5 end-to-end MySQL 8.4 integration tests covering D1 internal/external, Flow C stale/clock-skew, retry/timeout/malformed fail-closed, secret masking, authoritative read seam, tenant & Staff isolation).
- **Tests executed & passed:** Full MySQL 8.4 `phpunit.m2.xml` (`17/17`, `266` assertions) + re-verified `MerchantIntegrationTest` after hardening + v1 `164/164` PHPUnit + Pint `--test` + `validate.py` + `test_validator.py` + `run_fake.py` + `eval/run_eval.py`; exact GitHub Actions CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Public webhook HMAC/dedup ingestion, channel adapters, inbox, AI/handoff, order/payment flows (deferred to M2.5–M2.8).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.5).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.4.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.4 (interfaces, adapters, sync/query services, MySQL 8.4 tests, green CI) and authorize **M2.5**.
