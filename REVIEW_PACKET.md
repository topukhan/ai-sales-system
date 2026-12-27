# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.2 (Database Schema & Models)

> **Status:** M2.1 **APPROVED** (`b724f40`); **M2.2 AUTHORIZED** (`25 tables per ADR0006-0009, composite (id,tenant_id) FKs, uniques/indexes, cross-tenant rejected at DB, MySQL 8.4 integration tests, prove NT-08, clean migrate + rollback. No auth/business logic, no weakening isolation, no secrets.`). **M2.3 NOT started.**

## 1. Objective
Implement the complete 25-table MySQL 8.4 schema, 25 modular Eloquent models across 7 modules, and real MySQL 8.4 integration tests proving `NT-08`, unique dedup keys, `P05` non-unique phone, `P07` `ON DELETE RESTRICT`, credential encryption/hidden serialization, and clean migrate + rollback in CI.

## 2. Business Context
- Implements exact persistence foundation locked in `ADR 0006–0009` (`P01–P08`, `D1–D3`) while keeping v1 `platform/` tables and 164 v1 PHPUnit tests untouched and green until M2.9 cutover.

## 3. Requirements (Reviewer M2.2 Checklist)
1. **25 tables per `ADR 0006–0009`:** 7 module migrations under `platform/database/migrations/m2/` + 25 models in `platform/app/Domain/{Tenancy,Catalog,Channels,Customers,Conversations,Orders,Audit}/Models/`.
2. **Composite `(id, tenant_id)` FKs, uniques, indexes:** Every parent has `UNIQUE(id, tenant_id)`; every child enforces composite `(parent_id, tenant_id)` / `(shop_id, tenant_id)` / `(tenant_id, user_id)` FKs; `webhook_events`/`messages`/`orders` unique dedup keys; non-unique `customers(tenant_id, normalized_phone)` (`P05`); `order_items` `ON DELETE RESTRICT` (`P07`).
3. **MySQL 8.4 authoritative tests (`NT-08`) + clean migrate/rollback:** `platform/phpunit.m2.xml` + `platform/tests/M2/DatabaseSchemaIsolationTest.php` fail loudly if not MySQL >= 8.0, prove 17 cross-tenant composite FK rejections (MySQL `1452`), dedup keys (`1062`), `ON DELETE RESTRICT` (`1451`), and full rollback (`0` M2 tables) + re-migrate (`25` M2 tables).
4. **No auth/business logic, no weakening isolation, no secrets:** Pure schema/models/DB tests; encrypted + `$hidden` credential fields verified against serialization leaks.

## 4. Proposed Changes (`m2/node-2-2-schema` from `b724f40`)
- **Migrations (7 files, 25 tables):** `platform/database/migrations/m2/2026_12_27_000001..000007_*.php`
- **Models (25 files, 7 modules):** `platform/app/Domain/{Tenancy,Catalog,Channels,Customers,Conversations,Orders,Audit}/Models/*.php`
- **MySQL 8.4 Tests & CI:** `platform/phpunit.m2.xml`, `platform/tests/M2/M2MysqlTestCase.php`, `platform/tests/M2/DatabaseSchemaIsolationTest.php`, `.github/workflows/ci.yml` (`m2-mysql` job)
- **Docs:** `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `docs/project/HANDOFF.md`

## 5. Affected Modules
- New isolated M2 persistence layer (`platform/database/migrations/m2/`, `platform/app/Domain/*/Models/`, `platform/tests/M2/`), `.github/workflows/ci.yml` (`m2-mysql` job), and state/handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), all v1 `platform/database/migrations/*.php`, v1 controllers/services/policies/views/tests, `tools/*`, legacy Python.

## 6. Architectural Implications
- Clean modular coexistence (`database/migrations/m2/` + `App\Domain\<Module>\Models\*` + `phpunit.m2.xml`) proves full MySQL 8.4 composite FK isolation immediately in Node 2.2 without breaking any of the 164 v1 tests before Nodes 2.3–2.9.

## 7. Risks
- SQLite does not enforce MySQL composite FK semantics identically -> mitigated permanently by asserting `DB::connection()->getDriverName() === 'mysql'` (`>= 8.0`) in `M2MysqlTestCase` and running `m2-mysql` on `mysql:8.4` in CI.

## 8. Research References
- Implemented strictly from accepted `ADR 0006–0009`, `CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`, and approved `M2_IMPLEMENTATION_INVENTORY.md`.

## 9. Test Strategy
- Local & CI MySQL 8.4: fresh migrate -> rollback (`--step=7`) -> verify 0 M2 tables -> re-migrate -> `phpunit.m2.xml` (`NT-08`, `1452`, `1062`, `1451`, encryption/hidden check) + Pint `--test`.
- Existing CI preserved: `engineering-os.yml`, `validate`, and v1 `platform` (164 PHPUnit + Vite + MySQL 8.4 migrate).

## 10. Implementation Evidence
- **Implemented:** 7 migrations (25 tables), 25 modular Eloquent models, MySQL 8.4 test harness & `DatabaseSchemaIsolationTest`, and `m2-mysql` CI job. Zero auth/business logic.
- **Tests written:** `platform/tests/M2/DatabaseSchemaIsolationTest.php` (6 MySQL 8.4 integration tests covering 25 tables, rollback/remigrate, 17 `NT-08` cross-tenant FK cases, dedup/P05, P07 `ON DELETE RESTRICT`, secret encryption/hidden).
- **Tests executed & passed:** Local MySQL 8.4 Docker + Pint + validator + eval executed before push; exact local & GitHub Actions CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Auth/Policies/business logic (explicitly deferred to M2.3–M2.8).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.3).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.2.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.2 (25-table schema, models, MySQL 8.4 `NT-08` + rollback tests, green CI) and authorize **M2.3** (auth/roles).
