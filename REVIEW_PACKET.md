# Review Packet (`REVIEW_PACKET.md`) — M1 Phase B1 (`ADR 0006`)

> **Status:** M1 Phase A **APPROVED** (`f9b38e1`); Phase B **AUTHORIZED** (`Start B1, tests before B2`). This packet submits **Batch B1 only** (`ADR 0006`) on `m1/phase-b-design`. Zero app code, zero migrations, zero UI changes, zero deploy.

## 1. Objective
Deliver M1 Phase B1 (`ADR 0006`: Tenancy Hierarchy, Composite Isolation & Scoped Access) satisfying all four B1 exit criteria in [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md) §5 before starting B2.

## 2. Business Context
- Locked hierarchy: `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Messenger, WhatsApp sharing one sales core).
- Locked `P08` / `D2`: `Owner` (full tenant), `Admin` (delegated), `Staff` (assigned `tenant` / `multi_shop` / `shop` scope); full RBAC deferred.
- Locked `P04` / `P07`: Owner/Admin payment verification; order cancel-only (zero `DELETE`).

## 3. Requirements (B1 Testable Exit Criteria)
1. Every tenant-owned table specifies composite `(id, tenant_id)` FK + single owning module -> [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md) §1 (25 tables across 7 modules).
2. Explicit `Role × Scope × Action` matrix with zero ambiguous cells blocking `Staff` from secrets, channels, policies, pricing, payment verification, and out-of-scope shops -> [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md) §3.
3. Fail-closed `TenantContext`/`ShopContext`, worker context reset (`finally`), and cross-tenant `404` rules with concrete negative test cases -> [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md) §2, §4, §5 (`NT-01`–`NT-08`).
4. `validate.py` + `test_validator.py` + baseline eval + CI pass green.

## 4. Proposed Changes (`m1/phase-b-design` from `f9b38e1`)
- **Added:** [docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md)
- **Updated:** [docs/decisions/README.md](docs/decisions/README.md), [docs/product/TENANCY_AND_ROLES.md](docs/product/TENANCY_AND_ROLES.md) (cleared stale OPEN marker -> D2/ADR 0006), [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), [docs/project/HANDOFF.md](docs/project/HANDOFF.md).

## 5. Affected Modules
- Design & governance docs only (`docs/decisions/`, `docs/product/TENANCY_AND_ROLES.md`, root state/review/handoff files).
- **Untouched:** `main` (`d5c4ba0`), `m1/phase-a-design` (`f9b38e1`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, legacy Python.

## 6. Architectural Implications
- Enforces tenant integrity in MySQL 8.x via `UNIQUE (id, tenant_id)` + composite FKs on every child table (`NT-08`).
- Eliminates hidden global session magic and worker context bleed via explicit `TenantContext`/`ShopContext` + `EnsureJobTenantContext` (`finally` reset, `NT-07`).
- Separates authorization denials cleanly: `403` for role-disallowed actions inside tenant; `404` for cross-tenant or unassigned-shop IDs (no existence leak).

## 7. Risks
- SQLite test runs do not prove MySQL 8.x composite FK enforcement -> M2 CI must run `NT-08` on MySQL 8.x.
- `Staff(shop)` single-shop invariant (`membership_shop_scopes` count == 1) must be enforced atomically in membership management transactions (cannot be expressed solely by a standard MySQL FK).

## 8. Research References
- Grounded in [ADR 0004](docs/decisions/0004-tenant-isolation.md), [ADR 0005](docs/decisions/0005-scratch-rebuild-and-m0-os.md), [SECRETS_AND_TENANCY.md](docs/architecture/SECRETS_AND_TENANCY.md), and approved [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md).

## 9. Test Strategy
- Design-only batch: verify structural/link/fixture integrity locally (`validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`) and via GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
- Runtime enforcement tests (`NT-01`–`NT-08`) become mandatory M2 CI gates (including MySQL 8.x).

## 10. Implementation Evidence
- **Implemented:** `ADR 0006`, ADR index update, `TENANCY_AND_ROLES.md` sync, and B1 handoff docs on `m1/phase-b-design`.
- **Tests written:** Negative test specification `NT-01`–`NT-08` in `ADR 0006` §5 (no app code in M1).
- **Tests executed & passed (local prior to commit):** `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6).
- **Tests failed:** `0`.
- **Not tested locally:** `platform/` PHPUnit suite (untouched; verified by GitHub Actions `ci.yml` on push).
- **Independently reviewed:** Not yet (B1 awaits Reviewer ChatGPT check before B2).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking B1.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Confirm B1 (`ADR 0006`) + green CI pass before proceeding to **B2** (`ADR 0007` & `ADR 0008`).
