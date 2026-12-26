# AGENTS.md — entrypoint for every agent

Read this first, then the documents for your task. The repository is the
project memory; chat history is not authoritative.

## Read order
1. [Project state](docs/project/PROJECT_STATE.md) — milestone, blockers, next action.
2. [Product vision](docs/product/PRODUCT_VISION.md) and [business rules](docs/product/BUSINESS_RULES.md).
3. [Engineering principles](docs/engineering/ENGINEERING_PRINCIPLES.md),
   [agent workflow](docs/engineering/AGENT_WORKFLOW.md),
   [decision policy](docs/engineering/DECISION_POLICY.md).
4. Task skill in `.agents/skills/` (guardian for any change; business-analysis
   for requirements; architecture-review for boundaries; skill-stewardship for
   skills; agent-handoff before ending a session).

## Non-negotiable rules
1. Decisions are Topu's. Normal technical work is autonomous; business policy,
   pricing, destructive/irreversible, production-secret/access and risky
   production changes need his approval. See decision policy.
2. If you don't know, say so. Never hallucinate status, prices, or facts.
3. Status words are separate claims: Implemented / Tested / Verified /
   Deployed. Deployment is not Done; Done = Topu's word or a verified criterion.
4. Contracts are the only coupling between parts. One shared sales domain;
   Website/Messenger/WhatsApp are adapters, never separate systems.
5. Simple means simple code, not missing basics: validation, duplicate checks,
   visible success/error feedback, form reset, reload/fresh paths verified.
6. Security first. Secrets only in env/vault, never repo/config/chat.
   Tenant isolation is designed in, never bolted on.
7. Production (sales.topukhan.pro.bd) stays untouched during M0 by default;
   any production change needs necessity, backup, rollback plan, verification.
8. Commits: small logical commits authored and committed only as
   `topukhan <topukhan735@gmail.com>`. No co-author trailers, ever (Topu,
   2026-12-25). Git history preservation is not required; starting clean is
   acceptable when Topu decides it.
9. Update [PROJECT_STATE.md](docs/project/PROJECT_STATE.md) and
   [HANDOFF.md](docs/project/HANDOFF.md) before ending work. State must match
   reality, with evidence (commit/test), not intention.
10. Verify before claiming: `python3 scripts/engineering-os/validate.py`,
    `python3 run_fake.py`, `python3 eval/run_eval.py` must pass.
11. Reviewer loop (Topu, 2026-12-25): EVERYTHING (UI, UX, backend, strategy, plan, execution) is discussed
    with ChatGPT reviewer first, then implemented, then reviewed again.
    Cloud browser, without login, prompt in
    [REVIEWER_PROMPT.md](docs/project/REVIEWER_PROMPT.md). Listen to its
    feedback, state your own reasoning too. Keep simple, never verbose.
12. Mandatory skills (Topu, 2026-12-25): every coding task MUST load and
    follow the relevant skill in `.agents/skills/` before writing code —
    UI/UX work: `web-design-guidelines` (Vercel) + `frontend-ui`, responsive
    mobile-first, no horizontal scroll, screenshot-verified on staging at
    phone width before calling UI ready. Security work/audits:
    `security-audit` (Cloudflare official skill). Backend/architecture:
    `architecture-review` + `engineering-guardian`. CI/CD and tests:
    guardian + quality strategy. If no skill covers the task, find a popular
    tested skill, vet it (source, license, scripts), add it via
    skill-stewardship, then use it. Working without the relevant skill is a
    rule violation, for Muse and any other AI agent.
13. Self-verification gate (Topu, 2026-12-25): Topu focuses on system design
    and architecture; testing is the agent's job, never his. Nothing is
    handed to Topu unchecked. Before reporting any UI ready: run
    tools/visual-check (mobile 390px + desktop, login/register/dashboard,
    horizontal overflow must be 0), read the screenshots yourself, fix and
    recheck. Before reporting any feature ready: tests + build + CI +
    staging smoke. Report only what was actually checked.
