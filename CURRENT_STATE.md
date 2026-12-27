# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Nodes 2.1–2.7 APPROVED; Node 2.8 submitted**)
- **Current phase:** M2 Node **2.8 — Orders, Payments & Cancel-Only Lifecycle** (tenant/shop order create+retrieve, D1 authoritative catalog/stock revalidation, exact `bcmath` pricing/delivery/COD snapshots, idempotency collapse, `P05` normalized phone + non-blocking duplicate warning, `P04` payment proof submission vs Owner/Admin locked verification/rejection + Staff `403`, `P07` cancel-only + slot boundary + `405 DELETE`, MySQL 8.4 `OS-01`–`OS-05` & `OS-10` tests) on `m2/node-2-8-orders-payments`; **Node 2.9 paused until Reviewer approves 2.8**
- **Active branch:** `m2/node-2-8-orders-payments` (branched from approved `m2/node-2-7-ai-handoff` `d53026b`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `d53026b` on `m2/node-2-7-ai-handoff` (`engineering-os` `52087066008`, `ci` `52087066093` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero UI changes in M2.8, zero secrets, zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Nodes 2.1–2.7:** APPROVED (`b724f40`, `d5eac82`, `3c38477`, `29453c3`, `307a2d7`, `e3852fb`, `d53026b`).
- **M2 Node 2.8 — Orders, Payments & Cancel-Only (`m2/node-2-8-orders-payments`):**
  - Added Domain `Orders` layer (`OrderStatus`, `PaymentStatus`, `OrderDomainException`, `PhoneNormalizer` for BD/E.164 `P05`, `OrderPricingCalculator` exact `bcmath` scale-2 pricing/delivery/free-threshold/COD/advance calculation ignoring all client/AI prices/discounts).
  - Added Application `Orders` services (`OrderService`: D1 authoritative revalidation via `AuthoritativeCatalogQueryService` failing closed `503` on external outage, DB-backed `(tenant_id, shop_id, conversation_id, idempotency_key)` dedup, `P05` non-blocking `duplicate_phone_warning` + audit, `P04` confirmation guard blocking unverified payments, `P07` cancel-only clearing active `conversation_slots` + writing `_post_cancel_boundary`; `PaymentService`: `P04` `submitPaymentProof` recording `SUBMITTED` only without mutating `Order.status`/`advance_paid`, locked Owner/Admin `verifySubmission` updating `advance_paid`/`due_amount`/`cod_collectible` via `bcmath` or rejecting back to `awaiting_payment`; `OrderQueryService`).
  - Added thin `OrderController` enforcing `Role×Shop` (`ManageOrders`, Owner/Admin-only `VerifyPayment`, `P07` `405` on `DELETE`) in `platform/routes/m2.php`, and unified `AiToolExecutor::recordPaymentProof()` through `PaymentService`.
  - Authored MySQL 8.4 `platform/tests/M2/OrderAndPaymentLifecycleTest.php`.

## Active Work
- Completing M2.8 verification, pushing `m2/node-2-8-orders-payments`, confirming green GitHub Actions CI (`engineering-os` & `ci` incl. `m2-mysql` + `platform`), and submitting M2.8 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.8)
- **M2.9:** Comprehensive tests, architecture/route audit tests, and CI verification.
- **M2.10:** M2 final review & sign-off.

## Blockers
- **M2.9 paused on:** Reviewer approval of M2.8 (orders/payments/cancel services, controllers, MySQL 8.4 tests, green CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (M2.9 will verify full 46-spec golden matrix & route/policy coverage across all M2.2–M2.8 modules).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1–M2.7 approved; M2.8 orders/payments/cancel on `m2/node-2-8-orders-payments`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.8 local checks:** Pint `--test`, real MySQL 8.4 `OrderAndPaymentLifecycleTest` + cross-node regression checks (`AuthRoleIsolationTest` & `AiOrchestrationSafetyTest`), v1 `164/164` PHPUnit suite, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `35/35` M2 MySQL 8.4 CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1–M2.7 APPROVED; M2.8 awaits Reviewer approval before M2.9.

## Next Action
1. Confirm MySQL 8.4 M2.8 tests + v1 PHPUnit + Pint + validator pass, push `m2/node-2-8-orders-payments`, and verify green GitHub Actions CI.
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.8 review.
