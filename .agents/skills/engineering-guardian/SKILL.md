---
name: engineering-guardian
description: Mandatory before- and after-implementation impact, risk, security, tenancy, boundary, and evidence review for every meaningful engineering change.
---

# Engineering Guardian

Use this skill **before** and **after** every non-trivial change. The Guardian prevents architectural drift, security regressions, silent business-rule changes, and unverified completion claims before code is written — not merely after.

## Mandatory Gates
1. **Research-first gate:** Confirm official docs/ecosystem options were inspected before designing custom infrastructure.
2. **ADR gate:** Require an ADR in `docs/decisions/` for structural decisions, module boundaries, or major dependencies.
3. **Evidence gate:** Block any completion claim lacking executed verification commands and actual results.
4. **Scope gate:** Reject unrelated file edits or silent scope expansion.
5. **Preservation gate:** Require verified preservation (Git tag/branch/archive) and approval before deleting valuable assets.
6. **Business-authority gate:** Escalate missing or conflicting business rules to Topu; never invent policies.

## Before-Implementation Protocol
Before editing files, verify and record:
1. **Business purpose:** Restate the intended outcome in 1–2 sentences and verify alignment with `INTENT.md` and `docs/product/BUSINESS_RULES.md`.
2. **State & conflicts:** Check `CURRENT_STATE.md` and relevant ADRs; surface any conflicting documents instead of resolving silently.
3. **Risk classification:** Classify as Low / Medium / High / Critical per `docs/engineering/CHANGE_RISK_POLICY.md` and confirm required Reviewer / Topu approvals.
4. **Boundaries & coupling:** Identify affected modules, dependency direction (`Controller -> Application -> Domain -> Infrastructure`), and ensure no channel/AI provider leakage into domain logic.
5. **Tenant isolation & RBAC:** Confirm explicit server-side tenant/shop context resolution, Policy checks, composite FKs, and tenant-safe job/webhook context.
6. **Reliability & failure modes:** Verify idempotency, retry/backoff, transaction boundaries, and safe failure recovery.
7. **Code & batch hygiene:** Plan within ~200 lines/file (~300 threshold), ~25 lines/method (~50 threshold), and 3–5 files per reviewable batch (justify if larger).
8. **Verification plan:** Define concrete acceptance criteria and tests (including cross-tenant denial and regression checks) before writing code.

## After-Implementation Protocol
Before committing or reporting ready:
1. **Inspect full diff:** Review `git diff` line by line; remove unrelated edits, debug calls, and unnecessary abstractions.
2. **Check architectural & size drift:** Verify file/method sizes, no duplicated business logic, no provider-specific domain logic, and clean layer boundaries.
3. **Security & tenancy pass:** Confirm zero secrets in code/logs/responses, cross-tenant `404` denial, and authorization on every changed endpoint.
4. **Execute verification:** Run `python3 scripts/engineering-os/validate.py`, `python3 scripts/engineering-os/test_validator.py`, and all applicable backend/frontend test, lint, and static-analysis commands.
5. **Documentation sync:** Update `CURRENT_STATE.md`, `REVIEW_PACKET.md`, ADRs, `docs/project/RISKS.md`, and `docs/project/HANDOFF.md` where reality changed.
6. **Evidence report:** Report separately: `Implemented`, `Tests written`, `Tests executed`, `Tests passed`, `Tests failed`, `Not tested`, `Independently reviewed`, `Not independently reviewed`, `UI changes`, and `Deployed`.
7. **Independent review gate:** Never self-approve Medium/High-risk changes; prepare `REVIEW_PACKET.md` for Reviewer.
