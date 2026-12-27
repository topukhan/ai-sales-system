# Review Packet (`REVIEW_PACKET.md`) — M1 Phase B2 (`ADR 0007`)

> **Status:** M1 Phase A & B1 **APPROVED** (`ADR 0006` Accepted); **B2 AUTHORIZED** (`Conversation+Handoff, HUMAN blocks AI, pre-send recheck, timeout no auto-AI, idempotent apology, tenant-scoped, auditable. Tests before B3. Minimal.`). Zero app code, zero migrations, zero UI changes, zero deploy.

## 1. Objective
Deliver M1 Phase B2 (`ADR 0007`: Conversation, Handoff & AI Safeguards) on `m1/phase-b-design` and verify tests/CI green before starting B3.

## 2. Business Context
- Locked `P01`: refund answered strictly from `ShopPolicy.refund_policy_text` else `HUMAN` handoff; AI never approves refunds.
- Locked `P02`: unknown -> `HUMAN`; only authorized members toggle `AI ↔ HUMAN`; `HUMAN` blocks AI.
- Locked `P03`: merchant-configurable timeout in minutes; at most one idempotent apology; **never** auto-returns `HUMAN -> AI`.
- Locked `D2` / `D3`: scoped `Owner`/`Admin`/`Staff` enforcement (`404` out-of-scope); minimal inbox handoff/unanswered/takeover/timeout indicators only (no notification center).

## 3. Requirements (Reviewer B2 Authorization Checklist)
1. **Conversation + Handoff core:** Shared 3-channel state model + allowlist transition guards (`lockForUpdate`, `422` reject on invalid transitions) -> [ADR 0007](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md) §1–§2.
2. **`HUMAN` blocks AI:** Inbound messages in `HUMAN` mode trigger zero AI jobs/calls -> `ADR 0007` §3.1 (`CH-02`).
3. **Pre-send recheck:** Async AI worker re-checks `handling_mode == AI` & `inbox_status != CLOSED` under `lockForUpdate` before sending -> `ADR 0007` §3.2 (`CH-03`).
4. **Timeout no auto-AI + idempotent apology:** `HandoffEpisode` lock + unique `handoff_apology:{conv}:{ep}` sends at most 1 apology and never auto-returns `HUMAN -> AI` -> `ADR 0007` §3.3 (`CH-04`–`CH-06`).
5. **Tenant-scoped & auditable:** `ADR 0006` `TenantContext`/`ShopContext` + `404` denial + 9 sanitized `audit_logs` events -> `ADR 0007` §4 (`CH-09`, `CH-10`).

## 4. Proposed Changes (`m1/phase-b-design` on top of approved `d0890f2`)
- **Added:** [docs/decisions/0007-conversation-handoff-and-ai-safeguards.md](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md) (75 lines).
- **Updated:** [docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md) (`Accepted`), [docs/decisions/README.md](docs/decisions/README.md), [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), [docs/project/HANDOFF.md](docs/project/HANDOFF.md).

## 5. Affected Modules
- Design & governance docs only (`docs/decisions/`, root state/review/handoff files).
- **Untouched:** `main` (`d5c4ba0`), `m1/phase-a-design` (`f9b38e1`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, legacy Python.

## 6. Architectural Implications
- Eliminates in-flight AI takeover races via pre-send `lockForUpdate` without holding DB locks during external LLM HTTP calls.
- Guarantees durable single-apology idempotency via DB unique `client_message_id` + episode lock rather than volatile cache keys.
- Keeps domain layer 100% free of AI SDK and channel SDK imports across Website, Messenger, and WhatsApp.

## 7. Risks
- Meta/WhatsApp 24h messaging window expiry during a delayed handoff timeout -> handled cleanly via `SKIPPED_WINDOW_EXPIRED` + `handoff.apology_skipped_window` audit (never retries indefinitely or toggles to `AI`).

## 8. Research References
- Grounded in accepted [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md), approved [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md), and [BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md).

## 9. Test Strategy
- Design-only batch: verify locally (`validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`) and via GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
- Runtime behavioral tests (`CH-01`–`CH-10`) become mandatory M2 CI gates alongside `NT-01`–`NT-08`.

## 10. Implementation Evidence
- **Implemented:** `ADR 0007`, `ADR 0006` `Accepted` status update, ADR index, and B2 handoff docs on `m1/phase-b-design`.
- **Tests written:** Deterministic test specs `CH-01`–`CH-10` in `ADR 0007` §5 (no app code in M1).
- **Tests executed & passed (local prior to commit):** `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6).
- **Tests failed:** `0`.
- **Not tested locally:** `platform/` PHPUnit suite (untouched; verified by GitHub Actions `ci.yml` on push).
- **Independently reviewed:** Not yet (B2 awaits Reviewer ChatGPT approval before B3).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking B2.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Confirm B2 (`ADR 0007`) + green CI pass and authorize **B3** scope.
