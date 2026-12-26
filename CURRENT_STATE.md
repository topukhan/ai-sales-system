# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-26 (Asia/Dhaka)
- **Current milestone:** `M0 — Engineering Operating System First`
- **Current phase:** M0 implementation and local verification complete on `m0/engineering-os`; ready for independent **Reviewer** diff review and **Topu** M0 sign-off
- **Active branch:** `m0/engineering-os` (branched from `main` at `711f55e`)
- **Last verified commit:** `e1f9ea5` (followed by this final handoff/review-packet commit on `m0/engineering-os`; pre-rebuild baseline `711f55e` preserved under tag `archive/pre-rebuild-v1`)
- **UI changes in M0:** `No` (zero changes to `platform/app/*`, `platform/resources/*`, `platform/database/*`, or `platform/tests/*`)

## Completed Work
- **Read-only repository reconnaissance (2026-12-26):** Complete 22-section audit of `platform/` v1, legacy Python prototype, Messenger integration, security posture, and M0 gaps — reviewed and approved by Topu & Reviewer.
- **Preservation baseline (`archive/pre-rebuild-v1` on `711f55e`):** Annotated tag created, pushed to `origin`, and restorability verified via `git archive` (`SalesConversationService.php` = 1,263 lines extracted cleanly).
- **Root constitution & ADR 0005 (`10319e3`):** Created `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `docs/templates/REVIEW_PACKET_TEMPLATE.md`, upgraded `AGENTS.md`, added ADR 0005 (superseding ADR 0002), and retired `docs/project/PROJECT_STATE.md`.
- **Engineering & product governance (`711a988`):** Upgraded 3-stage pipeline (`AGENT_WORKFLOW.md`), coding/layer standards (`ENGINEERING_PRINCIPLES.md`), 4-tier risk matrix (`CHANGE_RISK_POLICY.md`, `DECISION_POLICY.md`), 12-layer testing/evidence strategy (`QUALITY_STRATEGY.md`), and aligned `BUSINESS_RULES.md`, `TENANCY_AND_ROLES.md`, `ROADMAP.md`, `RISKS.md`.
- **Five core portable skills (`3f18548`):** Upgraded `engineering-guardian`, `business-analysis`, `architecture-review`, `skill-stewardship`, and `agent-handoff` in `.agents/skills/` to full operational protocols.
- **Primary-source research & salvage inventory (`bcde726`):** Published `docs/engineering/research/LARAVEL_ECOSYSTEM.md` (Laravel 13 + `laravel/ai` SDK + tenancy/RBAC/queues/Meta/Vue Adopt/Reject/Defer), `docs/engineering/research/NUNO_MADURO_PRACTICES.md` (Pest + `arch()`, Pint, Larastan, selective `essentials` Adopt/Reject/Defer), and `docs/project/SALVAGE_INVENTORY.md`.
- **Validator, fixture tests, CI & ops script (`f5b789a`):** Upgraded `scripts/engineering-os/validate.py`, added `scripts/engineering-os/test_validator.py` (6 tests: valid repo pass + 5 malformed fixtures fail), added `.github/workflows/engineering-os.yml`, fixed `.github/workflows/ci.yml` Vite-before-test ordering, and sanitized `tools/prod-cutover.sh` to env-based variables.
- **Fresh independent agent verification & audit polish (`e1f9ea5`):** Invoked a zero-context read-only subagent from `AGENTS.md`; it accurately extracted product scope, locked hierarchy, authorities, open decisions, branch/tag, and next action. Resolved every real gap it surfaced (aligned `SKILL_GOVERNANCE.md`, `ADR_TEMPLATE.md`, `PULL_REQUEST_TEMPLATE.md`, `REVIEWER_PROMPT.md`, and embedded the full 29-item M0 checklist directly in `REVIEW_PACKET.md`).

## Active Work
- Pushing `m0/engineering-os` to `origin` and verifying green GitHub Actions CI (`engineering-os.yml` and `ci.yml`).
- Submitting [REVIEW_PACKET.md](REVIEW_PACKET.md) to Reviewer and Topu for M0 completion approval.

## Pending Work (Blocked on M0 Sign-Off)
- **M1 — Domain & Architecture Foundation:** Resolve the 5 `OPEN` business policies in [INTENT.md](INTENT.md), design `TENANT -> MULTIPLE SHOPS -> CHANNELS` domain model, ADRs, critical business flows, and golden behavioral test specifications.
- **M2 — Technical Foundation:** Finalize Laravel 13 + Vue 3 + TypeScript stack, scaffold modular monolith, auth/RBAC, explicit tenant context, MySQL schema, queues, Pest/Pint/Larastan/Arch CI, migrate golden evals, and retire legacy Python prototype (with Topu approval).
- **M3+ — Product Implementation:** Incremental backend modules + screen-by-screen Vue frontend across Website, Messenger, and WhatsApp channels.

## Blockers
- **M1 start blocked on:** Independent **Reviewer** sign-off on M0 (`REVIEW_PACKET.md`) and **Topu's** formal M0 completion approval (M0 criteria #27–#29).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) for the full risk register. Top active risks:
- Cross-tenant isolation and missing RBAC in v1 `platform/` (addressed in M1/M2 rebuild; `platform/` is untouched salvage source during M0).
- Synchronous webhook/AI processing in v1 `platform/` (replaced by queued idempotent ingestion in M1/M2).
- Historical v1 docs under `docs/architecture/` remain for salvage reference; document hierarchy in `AGENTS.md` governs precedence.

## Repository vs Runtime State
- **Repository state:** Branch `m0/engineering-os` ready for push; `main` untouched at `711f55e`; preservation tag `archive/pre-rebuild-v1` on `origin` at `711f55e`. `platform/` v1 and legacy Python remain read-only salvage sources.
- **Runtime / production state:** External `test-sales` and `sales` servers are untouched by M0. No deployment performed or claimed.

## Verification Evidence
- **Preservation tag:** `archive/pre-rebuild-v1` pushed to `origin` (`997b74829c1bd6d57a3e065123f05dbf1599a71f` -> `711f55e`); `git archive` verified restorable.
- **`python3 scripts/engineering-os/validate.py`:** PASSED (`Engineering OS validation OK (41 required files, 8 skills)`).
- **`python3 scripts/engineering-os/test_validator.py`:** PASSED (`6/6 tests OK` — valid repo passes + 5 deliberately malformed fixtures fail).
- **`bash -n tools/prod-cutover.sh`:** PASSED (exit 0; zero hardcoded paths, usernames, DB names, or domains).
- **`python3 run_fake.py` & `python3 eval/run_eval.py`:** PASSED (`Validator: OK`, `6/6 passed`).
- **Fresh independent agent comprehension test:** PASSED (zero-context `research` subagent accurately reconstructed all M0 rules from repo files alone; surfaced audit items resolved in `e1f9ea5` + this commit).
- **Platform PHPUnit suite (`php artisan test`):** Not executed locally (`platform/vendor` not installed during M0); verified by GitHub Actions `ci.yml` on branch push.
- **Independent Reviewer sign-off:** Not yet completed (awaiting Reviewer response to `REVIEW_PACKET.md`).

## Next Action
1. Push `m0/engineering-os` to `origin` and confirm both GitHub Actions workflows (`engineering-os.yml` and `ci.yml`) pass green.
2. Hand [REVIEW_PACKET.md](REVIEW_PACKET.md) to **Reviewer** (independent M0 review) and **Topu** (M0 completion approval).
3. After Reviewer + Topu approval, merge `m0/engineering-os` into `main` and begin **M1 — Domain & Architecture Foundation**.
