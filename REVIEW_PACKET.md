# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.8 (Orders, Payments & Cancel-Only)

> **Status:** M2.1–M2.7 **APPROVED** (`d53026b`); **M2.8 AUTHORIZED** (`tenant/shop order create+retrieve, validate vs authoritative product/price/availability, idempotent no duplicates, payment status from authoritative records, AI never claims payment success unverified, cancellation eligibility+auth, ownership+Role×Shop, no unauthorized refund/payment-state change, provider timeout/ambiguous safe, MySQL+golden tests. Merchant authoritative, no fabricated status, HUMAN/pre-send intact, preserve P01-P08/ADRs (P04 claim!=verified, P05 phone+conversation duplicate warning, P06 external authority, P07 cancel-only).`). **M2.9 NOT started.**

## 1. Objective
Implement server-authoritative order creation/retrieval, exact `bcmath` pricing/delivery/COD snapshots, idempotency, `P05` normalized phone + non-blocking duplicate warning, `P04` payment proof submission vs Owner/Admin locked verification/rejection, `P07` cancel-only lifecycle with slot clearing & `405 DELETE`, and real MySQL 8.4 `OS-01`–`OS-05` + `OS-10` verification tests.

## 2. Business Context
- Enforces `ADR 0009` (`P04`–`P07`, `D1`, `OS-01`–`OS-10`), `ADR 0006` (`D2` `Role×Shop`: `Staff` denied `403` on payment verify; cross-tenant/sibling-shop `404`), and `ADR 0008` (AI payment proof unified through `PaymentService` -> `SUBMITTED` only, never `VERIFIED`).

## 3. Requirements (Reviewer M2.8 Checklist)
1. **Authoritative order create + retrieve & idempotency (`OS-01`, `D1`/`P06`):** `OrderService::createOrder` revalidates every item against M2.4 `AuthoritativeCatalogQueryService` (external merchant API outage fails closed `503` with zero fabricated order; out-of-stock or `qty > stock_count` rejected `422`), computes `subtotal`/`discount`/`delivery_charge`/`cod_fee`/`grand_total`/`advance_paid`/`due_amount`/`cod_collectible` strictly via `bcmath` (`OrderPricingCalculator`, ignoring forged client/AI prices/discounts/statuses), and collapses duplicate `(tenant_id, shop_id, conversation_id, idempotency_key)` requests to one order.
2. **Customer identity & duplicate phone warning (`P05`, `OS-02`):** `PhoneNormalizer` canonicalizes BD/E.164 phone numbers; matching an existing phone in the same tenant sets `orders.duplicate_phone_warning = true` and audits `order.duplicate_phone_warning` without blocking the order or auto-merging unverified `ChannelIdentity`.
3. **Payment claim ≠ verified & Owner/Admin-only verify (`P04`, `OS-03`, `OS-04`):** `PaymentService::submitPaymentProof` (used by both HTTP and `AiToolExecutor`) records `OrderPaymentSubmission(status='submitted')` and sets `payment_status = 'proof_submitted'` ONLY (`Order.status` stays `pending`, `advance_paid` stays `0.00`). Confirming an order while `payment_status ∈ {awaiting_payment, proof_submitted}` is rejected `422`. `PaymentService::verifySubmission` (gated by `M2Action::VerifyPayment` -> Owner/Admin only, Staff `403`) atomically updates `advance_paid`/`due_amount`/`cod_collectible` via `bcmath` under `lockForUpdate` or rejects back to `awaiting_payment`, blocking double-verification (`422`).
4. **Cancel-only lifecycle & slot clearing (`P07`, `OS-05`):** `DELETE /m2/shops/{shop}/orders/{order}` returns `405 Method Not Allowed` for every role. `OrderService::cancelOrder` requires `cancellation_reason`, transitions `PENDING|CONFIRMED -> CANCELLED`, deletes active order `conversation_slots`, writes authoritative `_post_cancel_boundary`, and blocks `CANCELLED -> CONFIRMED`, double-cancel, and post-cancel payment proofs (`422`).
5. **Ownership & `Role×Shop` isolation (`OS-10`):** Every `OrderController` endpoint runs inside `ResolveTenantContext` + `ResolveShopContext` + `Gate::authorize` (`ManageOrders` / `VerifyPayment`), returning `404` on cross-tenant/sibling-shop IDs and `422` if a foreign tenant's `product_id` or `delivery_zone_id` is passed.

## 4. Proposed Changes (`m2/node-2-8-orders-payments` from `d53026b`)
- **Domain (`platform/app/Domain/Orders/`):** `Enums/{OrderStatus,PaymentStatus}.php`, `Exceptions/OrderDomainException.php`, `Services/{PhoneNormalizer,OrderPricingCalculator}.php`.
- **Application & HTTP:** `platform/app/Application/Orders/{OrderService,PaymentService,OrderQueryService}.php`, `platform/app/Http/Controllers/M2/OrderController.php`, `platform/routes/m2.php`, `platform/app/Application/Ai/AiToolExecutor.php` (unified `P04` proof delegation).
- **MySQL 8.4 Tests:** `platform/tests/M2/OrderAndPaymentLifecycleTest.php`.

## 5. Affected Modules
- `Orders` (Domain/Application), `Http/Controllers/M2/OrderController`, `routes/m2.php`, `AiToolExecutor`, `tests/M2/OrderAndPaymentLifecycleTest.php`, and handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), M2.2–M2.7 migrations/auth/catalog/webhooks/inbox/AI guards, v1 code/views, `tools/*`, legacy Python.

## 6. Architectural Implications
- Completes all core M2.2–M2.8 functional modules cleanly ahead of M2.9 full test/audit/CI consolidation.

## 7. Risks
- External merchant API timeouts during order creation intentionally return `503` (fail-closed) rather than falling back to stale local prices/stock (`D1`/`P06`).

## 8. Research References
- Implemented strictly from accepted `ADR 0006`, `ADR 0008`, and `ADR 0009` (`P04`–`P07`, `OS-01`–`OS-10`).

## 9. Test Strategy
- Real MySQL 8.4 (`phpunit.m2.xml`): `OrderAndPaymentLifecycleTest` (`OS-01`–`OS-05`, `OS-10`: forged prices ignored, `bcmath` delivery/COD/free-threshold, idempotent retry, stock-exceeded `422`, external outage `503`, `P05` duplicate phone warning, `P04` proof vs Owner/Admin verify/reject & Staff `403`, double-verify `422`, `P07` `405` DELETE, cancel slot boundary, terminal `CANCELLED` guards, cross-tenant `404`/`422`) + regression run on `AuthRoleIsolationTest` & `AiOrchestrationSafetyTest`.
- Legacy v1 regression (`phpunit.xml`): all 164 v1 PHPUnit tests pass.
- Style & governance: Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** `Domain/Orders` enums/exception/`PhoneNormalizer`/`OrderPricingCalculator`, `Application/Orders` `OrderService`/`PaymentService`/`OrderQueryService`, `OrderController`, `routes/m2.php`, unified `AiToolExecutor`, and MySQL 8.4 tests.
- **Tests written:** `OrderAndPaymentLifecycleTest.php` (3 comprehensive MySQL 8.4 integration tests covering `OS-01`–`OS-05`, `OS-10`, `P04`–`P07`).
- **Tests executed & passed:** Pint `--test`, real MySQL 8.4 `OrderAndPaymentLifecycleTest` + cross-node regressions, v1 `164/164` PHPUnit, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `35/35` M2 MySQL 8.4 CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Full M2.9 cross-module route/policy audit & E2E 3-channel parity sweep (scheduled for M2.9).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.9).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.8.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.8 (orders/payments/cancel services, controllers, MySQL 8.4 tests, green CI) and authorize **M2.9**.
