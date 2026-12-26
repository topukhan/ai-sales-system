# AGENTS.md — Universal Agent Entrypoint

Read this file first, then follow the authoritative reading order. The **repository** is the single authoritative project memory; chat history is temporary and non-authoritative.

## 1. Mandatory Reading Order
1. [INTENT.md](INTENT.md) — product vision, first-release scope, locked architecture, and `OPEN` decisions.
2. [CURRENT_STATE.md](CURRENT_STATE.md) — current milestone, completed/active/pending work, blockers, verification evidence, and next action.
3. [REVIEW_PACKET.md](REVIEW_PACKET.md) — active review context (when reviewing or continuing a task).
4. Governance & standards:
   - [Engineering principles](docs/engineering/ENGINEERING_PRINCIPLES.md)
   - [Three-stage workflow](docs/engineering/AGENT_WORKFLOW.md)
   - [Risk & approval policy](docs/engineering/CHANGE_RISK_POLICY.md) and [Decision policy](docs/engineering/DECISION_POLICY.md)
   - [Quality & testing strategy](docs/engineering/QUALITY_STRATEGY.md) and [Security baseline](docs/engineering/SECURITY_BASELINE.md)
5. Relevant ADRs in [docs/decisions/](docs/decisions/README.md) and product rules in [docs/product/BUSINESS_RULES.md](docs/product/BUSINESS_RULES.md).
6. Load the matching skill(s) from `.agents/skills/<skill-name>/SKILL.md` **before** acting.

## 2. Authority Hierarchy
- **Topu (Product Owner):** Final authority on product vision, business rules, pricing, priorities, scope, high-risk/irreversible changes, and milestone approval.
- **Reviewer (Architecture Authority):** Final authority on architecture, module boundaries, engineering standards, significant implementation plans, and significant diff reviews. Cannot override Topu's business decisions.
- **Primary Agent (Implementer):** Autonomous on normal, reversible technical work within approved architecture. Never silently invent/change business rules or self-approve high-risk changes.
- **Document hierarchy (highest first):**
  1. Explicit owner-approved business decisions
  2. Approved ADRs (`docs/decisions/`)
  3. [INTENT.md](INTENT.md)
  4. Current engineering standards (`docs/engineering/`)
  5. [CURRENT_STATE.md](CURRENT_STATE.md)
  6. [REVIEW_PACKET.md](REVIEW_PACKET.md)
  7. Historical implementation records (`platform/`, legacy Python, archived notes)
- If documents conflict, surface the conflict explicitly and request resolution — never silently pick the convenient document.

## 3. Core Skills Discovery
Canonical portable skills live in `.agents/skills/<name>/SKILL.md`:
- `engineering-guardian` — mandatory before and after every meaningful change.
- `business-analysis` — actors, rules, flows, acceptance criteria before design/code.
- `architecture-review` — boundaries, coupling, tenancy, alternatives, ADRs before structural changes.
- `skill-stewardship` — discover, audit, adopt, version, and retire skills safely (external scripts are untrusted until reviewed & owner-approved).
- `agent-handoff` — update `CURRENT_STATE.md`, `REVIEW_PACKET.md`, and `docs/project/HANDOFF.md` before ending work.
- Additional adopted skills: `frontend-ui`, `web-design-guidelines`, `security-audit` (see [SKILL_GOVERNANCE.md](docs/engineering/SKILL_GOVERNANCE.md)).

## 4. Non-Negotiable Engineering & Review Rules
1. **Three-stage review pipeline:** Stage 1 Research & Design -> Stage 2 Plan & Review -> Stage 3 Implementation & Diff Review (proportional to risk; target 3–5 files per reviewable batch). See [AGENT_WORKFLOW.md](docs/engineering/AGENT_WORKFLOW.md).
2. **Six mandatory gates:** Research-first, ADR, Evidence, Scope, Preservation, Business-authority.
3. **Locked architecture:** Modular monolith; `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Messenger, WhatsApp share one sales domain); explicit server-side tenant isolation; provider-neutral AI layer; queued idempotent webhooks; catalog != inventory != orders; customer identity != ad attribution.
4. **Coding standards:** Target ~200 lines/file (300 review threshold), ~25 lines/method (50 review threshold), PSR-12 / strict types, thin controllers, `Controller -> Application -> Domain -> Infrastructure`, strict TypeScript on new Vue screens. See [ENGINEERING_PRINCIPLES.md](docs/engineering/ENGINEERING_PRINCIPLES.md).
5. **Risk & approval policy:** Low risk = autonomous; Medium = documented design + proportionate review; High = independent review + owner approval where business impact exists; Critical/Irreversible = explicit human approval required. See [CHANGE_RISK_POLICY.md](docs/engineering/CHANGE_RISK_POLICY.md).
6. **Repository & Git protection:** Preserve Git history; never `git reset --hard`, blind `git clean -fd`, force-push, or rewrite history. Commits must be small, logical, authored and committed **only** as `topukhan <topukhan735@gmail.com>` with **no co-author trailers**.
7. **Honest evidence:** Always separate `Implemented`, `Tests written`, `Tests executed`, `Tests passed`, `Tests failed`, `Not tested`, `Independently reviewed`, `Not independently reviewed`, and `Deployed`. Never claim a test passed without executing it, and never claim independent review happened when it did not.
8. **Security first:** Never commit or log secrets. Encrypt merchant credentials at rest. Always verify cross-tenant denial.
9. **Verification before handoff:** Run `python3 scripts/engineering-os/validate.py`, `python3 scripts/engineering-os/test_validator.py`, and all applicable test/lint/build checks. Update [CURRENT_STATE.md](CURRENT_STATE.md), [REVIEW_PACKET.md](REVIEW_PACKET.md), and [docs/project/HANDOFF.md](docs/project/HANDOFF.md) before ending any session.
