# Review Packet (`REVIEW_PACKET.md`) — M1 Phase B4 (`ADR 0009`)

> **Status:** M1 Phase A & B1–B3 **APPROVED** (`ADR 0006–0008` Accepted); **B4 AUTHORIZED** (`Orders: phone primary+conversation ID, tenant duplicate warning not reject, payment claim not verified, external authoritative else ours, verified idempotent webhooks, no stale overwrite, cancel only no delete. Tests before B5. Minimal.`). Zero app code, zero migrations, zero UI changes, zero deploy.

## 1. Objective
Deliver M1 Phase B4 (`ADR 0009`: Orders, Customer Identity, Payments & External Sync) on `m1/phase-b-design` and verify tests/CI green before B5.

## 2. Business Context
- Locked `P04`: AI never verifies payment; claim/screenshot -> `SUBMITTED` only; order stays `PENDING`; `Owner`/`Admin` verifies.
- Locked `P05`: tenant-scoped `normalized_phone` primary + `conversation_id`; duplicate phone = non-blocking warning (no rejection, no unverified auto-merge).
- Locked `P06` / `D1`: external merchant site/DB authoritative via secure API/verified idempotent stale-protected webhooks; no website -> our DB authoritative; no anonymization engine in M1.
- Locked `P07`: orders never deleted, cancel-only.

## 3. Requirements (Reviewer B4 Authorization Checklist)
1. **Phone primary + conversation ID + duplicate warning:** Tenant-scoped `normalized_phone` (non-unique) + immutable `conversation_id`; duplicate sets `duplicate_phone_warning=true` without rejecting -> [ADR 0009](docs/decisions/0009-orders-identity-payments-and-external-sync.md) §1 (`OS-01`, `OS-02`).
2. **Payment claim ≠ verified:** `OrderPaymentSubmission(SUBMITTED)` keeps order `PENDING` & `advance_paid` unchanged; `Owner`/`Admin` verifies (`Staff` `403`); unpaid confirm rejected `422` -> `ADR 0009` §2 (`OS-03`, `OS-04`).
3. **External authoritative else ours:** `EXTERNAL_API` (manual stock overwrite rejected `422`) vs `INTERNAL` (external webhook rejected `409`) -> `ADR 0009` §3 (`OS-06`).
4. **Verified idempotent webhooks + no stale overwrite:** Raw-body HMAC `hash_equals` before JSON parse (`403`), server-resolved tenant/shop, unique `(tenant_id, product_source_id, external_event_id)` (`IGNORED_DUPLICATE`), `lockForUpdate` + monotonic `source_version`/`occurred_at` guard (`IGNORED_STALE`) -> `ADR 0009` §3 (`OS-07`–`OS-09`).
5. **Cancel-only, never delete:** Zero `DELETE` route (`405`), `ON DELETE RESTRICT` on `order_items`, terminal `CANCELLED` rejects `422`, clears conversation slots/boundary -> `ADR 0009` §2 (`OS-05`).

## 4. Proposed Changes (`m1/phase-b-design` on top of approved `dc3edbf`)
- **Added:** [docs/decisions/0009-orders-identity-payments-and-external-sync.md](docs/decisions/0009-orders-identity-payments-and-external-sync.md).
- **Updated:** [docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md) (`Accepted`), [docs/decisions/README.md](docs/decisions/README.md), [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), [docs/project/HANDOFF.md](docs/project/HANDOFF.md).

## 5. Affected Modules
- Design & governance docs only (`docs/decisions/`, root state/review/handoff files).
- **Untouched:** `main` (`d5c4ba0`), `m1/phase-a-design` (`f9b38e1`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, legacy Python.

## 6. Architectural Implications
- Keeps `Customer != ChannelIdentity != AdAttribution != Order` cleanly separated without blocking legitimate shared-phone buyers (`P05`).
- Enforces end-to-end commercial integrity across `OrderService`, payment verification, and external merchant sync with zero last-write-wins overwrites.

## 7. Risks
- External systems without integer `source_version` rely on UTC `occurred_at` timestamps -> M2 sync contract requires UTC ISO-8601 timestamps and logs `sync.stale_ignored` for operator visibility.

## 8. Research References
- Grounded in accepted [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0007](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md), [ADR 0008](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md), [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md), and [BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md).

## 9. Test Strategy
- Design-only batch: verify locally (`validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`) and via GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
- Runtime tests `OS-01`–`OS-10` become mandatory M2 CI gates alongside `NT-01`–`NT-08`, `CH-01`–`CH-10`, and `PA-01`–`PA-10`.

## 10. Implementation Evidence
- **Implemented:** `ADR 0009`, `ADR 0008` `Accepted` status update, ADR index, and B4 handoff docs on `m1/phase-b-design`.
- **Tests written:** Deterministic test specs `OS-01`–`OS-10` in `ADR 0009` §4 (no app code in M1).
- **Tests executed & passed (local prior to commit):** `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6).
- **Tests failed:** `0`.
- **Not tested locally:** `platform/` PHPUnit suite (untouched; verified by GitHub Actions `ci.yml` on push).
- **Independently reviewed:** Not yet (B4 awaits Reviewer ChatGPT approval before B5).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking B4.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Confirm B4 (`ADR 0009`) + green CI pass and authorize **B5** scope.
