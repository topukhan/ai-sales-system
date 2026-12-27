# Review Packet (`REVIEW_PACKET.md`) — M1 Phase B3 (`ADR 0008`)

> **Status:** M1 Phase A, B1 & B2 **APPROVED** (`ADR 0006` & `ADR 0007` Accepted); **B3 AUTHORIZED** (`Policy+AI: no promise without merchant policy, ambiguous refund->handoff, AI no payment verify, tenant/auth on tools, fail closed unknown, auditable policy. Tests before B4. Minimal.`). Zero app code, zero migrations, zero UI changes, zero deploy.

## 1. Objective
Deliver M1 Phase B3 (`ADR 0008`: Policy Grounding, AI Tool Authorization & Fail-Closed Guards) on `m1/phase-b-design` and verify tests/CI green before B4.

## 2. Business Context
- Locked `P01`: refund answered strictly from `ShopPolicy.refund_policy_text` else `HUMAN` handoff; AI never approves refunds.
- Locked `P02`: unknown catalog/policy/zone fails closed -> `HUMAN`.
- Locked `P04`: AI never verifies payment; claim/screenshot creates `SUBMITTED` only; `Order` remains `PENDING` until `Owner`/`Admin` confirms.
- Locked `D2` / `ADR 0006`: tenant/shop server-bound context & scoped authorization on every tool and policy mutation.

## 3. Requirements (Reviewer B3 Authorization Checklist)
1. **No promise without merchant policy:** Grounded strictly in active `ShopPolicy` snapshot; absent policy -> zero promise + handoff -> [ADR 0008](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md) §1.1 (`PA-01`, `PA-02`).
2. **Ambiguous refund -> handoff:** Ambiguous/exception/approval refund asks -> `AI -> HUMAN` immediately -> `ADR 0008` §1.2 (`PA-03`).
3. **AI no payment verify:** `submitPaymentProof` records `SUBMITTED` only; `verifyPayment` never registered -> `ADR 0008` §1.3, §2 (`PA-04`, `PA-05`).
4. **Tenant/auth on tools:** Server-bound `TenantContext`/`ShopContext`, explicit allowlist, forbidden tools excluded, forged IDs/prices rejected -> `ADR 0008` §2 (`PA-05`, `PA-06`).
5. **Fail closed on unknown:** Unknown product/zone, stale external stock, malformed JSON, or AI outage -> zero invention + handoff + post-output guard -> `ADR 0008` §1.4–§1.5 (`PA-07`, `PA-09`).
6. **Auditable policy:** Monotonic `ShopPolicy.policy_version`, `Owner`/`Admin`-only writes (`Staff` `403`), 7 sanitized `audit_logs` events -> `ADR 0008` §3 (`PA-08`, `PA-10`).

## 4. Proposed Changes (`m1/phase-b-design` on top of approved `4feabae`)
- **Added:** [docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md).
- **Updated:** [docs/decisions/0007-conversation-handoff-and-ai-safeguards.md](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md) (`Accepted`), [docs/decisions/README.md](docs/decisions/README.md), [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), [docs/project/HANDOFF.md](docs/project/HANDOFF.md).

## 5. Affected Modules
- Design & governance docs only (`docs/decisions/`, root state/review/handoff files).
- **Untouched:** `main` (`d5c4ba0`), `m1/phase-a-design` (`f9b38e1`), `archive/pre-rebuild-v1` (`711f55e`), all `platform/*`, `tools/*`, `.github/*`, legacy Python.

## 6. Architectural Implications
- Keeps `Domain` 100% provider-neutral behind `AiGatewayContract` (`laravel/ai` vs thin HTTP client stays an Infrastructure swap in M2).
- Enforces defense-in-depth against LLM hallucination & prompt injection: server-bound tool context + forbidden-tool exclusion + deterministic post-output guard.

## 7. Risks
- Overly broad post-output guard heuristics could false-positive legitimate grounded policy answers -> guard checks structured action/claim flags alongside explicit patterns and logs `ai.output_rejected_guard` for tuning in M2 evals.

## 8. Research References
- Grounded in accepted [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md), accepted [ADR 0007](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md), [M1_PHASE_A_DESIGN.md](docs/architecture/M1_PHASE_A_DESIGN.md), and [BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md).

## 9. Test Strategy
- Design-only batch: verify locally (`validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`) and via GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
- Runtime tests `PA-01`–`PA-10` become mandatory M2 CI gates alongside `NT-01`–`NT-08` and `CH-01`–`CH-10`.

## 10. Implementation Evidence
- **Implemented:** `ADR 0008`, `ADR 0007` `Accepted` status update, ADR index, and B3 handoff docs on `m1/phase-b-design`.
- **Tests written:** Deterministic test specs `PA-01`–`PA-10` in `ADR 0008` §4 (no app code in M1).
- **Tests executed & passed (local prior to commit):** `validate.py`, `test_validator.py` (6/6), `run_fake.py`, `eval/run_eval.py` (6/6).
- **Tests failed:** `0`.
- **Not tested locally:** `platform/` PHPUnit suite (untouched; verified by GitHub Actions `ci.yml` on push).
- **Independently reviewed:** Not yet (B3 awaits Reviewer ChatGPT approval before B4).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking B3.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Confirm B3 (`ADR 0008`) + green CI pass and authorize **B4** scope.
