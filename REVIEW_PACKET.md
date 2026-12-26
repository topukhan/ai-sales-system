# Review Packet (`REVIEW_PACKET.md`) — M0: Engineering Operating System First

> **Purpose:** Independent review packet for Reviewer (Architecture Authority) and Topu (Product Owner). Prepared so an independent reviewer can evaluate M0 completion without prior chat history.

## 1. Objective
Complete **M0 — Engineering Operating System First** on branch `m0/engineering-os` (branched from `main` at `711f55e`) before starting M1 domain modeling or M2 Laravel application scaffolding for the scratch rebuild.

## 2. Business Context
- Topu approved a **scratch rebuild** (no real production users or customer data) to replace the accumulated structural debt in `platform/` v1 (`SalesConversationService` at 1,263 lines, `Inbox.vue` at 1,054 lines, flat `Merchant` schema lacking `Shop`/`Customer`/`WhatsApp`/queues).
- On 2026-12-26, Topu and Reviewer approved the read-only reconnaissance findings and all 5 M0 decisions:
  1. Preserve full Git history and tag `archive/pre-rebuild-v1` on `711f55e`.
  2. Adopt root `INTENT.md`, `CURRENT_STATE.md`, and `REVIEW_PACKET.md`; retire `docs/project/PROJECT_STATE.md`.
  3. Add Engineering OS CI validation, fix `.github/workflows/ci.yml` Vite-before-test build order, and sanitize `tools/prod-cutover.sh` to env-based variables.
  4. Keep the 5 unresolved business policies explicitly `OPEN` in `INTENT.md` for M1 Topu resolution.
  5. Deliver this review packet for independent Reviewer sign-off before M1 begins.

## 3. Requirements
- Satisfy all 29 M0 acceptance criteria (Master Prompt §20) without scaffolding the new Laravel app, modifying existing `platform/` application code, or changing any UI (`UI changes: No`).
- Preserve full Git history and verify tag restorability.
- Establish operational governance docs, 5 actionable portable skills, official Laravel 13 + Nuno Maduro ecosystem research with Adopt/Reject/Defer decisions, structured salvage inventory, upgraded Engineering OS validator with positive + malformed-fixture tests, green CI, and fresh independent agent comprehension verification.

## 4. Proposed Changes
*Updated with final commit hashes and file list upon Batch 6 completion.*

## 5. Affected Modules
- Root governance constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `README.md`)
- Architecture Decisions (`docs/decisions/0002`, `0005`, `README.md`)
- Engineering governance & research (`docs/engineering/*`, `docs/engineering/research/*`)
- Product rules alignment (`docs/product/*`) and project salvage/risk/roadmap docs (`docs/project/*`)
- Core Agent Skills (`.agents/skills/{engineering-guardian,business-analysis,architecture-review,skill-stewardship,agent-handoff}/SKILL.md`)
- Validator & CI (`scripts/engineering-os/validate.py`, `scripts/engineering-os/test_validator.py`, `.github/workflows/engineering-os.yml`, `.github/workflows/ci.yml`)
- Ops script hygiene (`tools/prod-cutover.sh`)
- **Untouched:** `platform/app/*`, `platform/resources/*`, `platform/database/*`, `platform/tests/*`, legacy Python prototype code (`UI changes: No`).

## 6. Architectural Implications
- Establishes clear authority hierarchy, 3-stage review pipeline, 6 mandatory gates, and file/method size thresholds (200/300 lines, 25/50 method lines) prior to M1 domain modeling.
- Locks `TENANT -> MULTIPLE SHOPS -> CHANNELS` modular monolith direction and documents concrete ecosystem Adopt/Reject/Defer choices (e.g., adopting `laravel/ai` with `Ai::build()` for per-tenant BYOK behind domain contracts, Pest + `arch()` tests, Pint, Larastan, selective `nunomaduro/essentials` while rejecting `Model::unguard()`, thin typed Meta Graph/WhatsApp HTTP adapters).
- Records superseding [ADR 0005](docs/decisions/0005-scratch-rebuild-and-m0-os.md) cleanly while keeping historical ADRs intact.

## 7. Risks
- **Governance drift between v1 docs and M0 docs:** Mitigated by explicit document authority hierarchy in `AGENTS.md`, retiring `PROJECT_STATE.md`, and automated validator checks.
- **Unverified CI breakages:** Mitigated by dedicated `engineering-os.yml` workflow, malformed-fixture validator tests, and fixing `ci.yml` Vite build ordering.
- **Premature app changes during M0:** Mitigated by strict scope discipline (`platform/` source untouched, `UI changes: No`).

## 8. Research References
- Official Laravel 13 Release Notes (`https://laravel.com/php/docs/releases`)
- Official Laravel AI SDK (`laravel/ai`) documentation (`https://laravel.com/php/docs/ai-sdk`)
- Pest PHP documentation (`https://pestphp.com/docs/upgrade-guide`, `https://pestphp.com/docs/installation`)
- Larastan (`https://github.com/larastan/larastan`), Nuno Maduro Essentials (`https://github.com/nunomaduro/essentials`), Spatie Permission (`https://spatie.be/docs/laravel-permission/v8/installation-laravel`), Meta WhatsApp Cloud API PHP guidance.
- Full evaluations recorded in [docs/engineering/research/LARAVEL_ECOSYSTEM.md](docs/engineering/research/LARAVEL_ECOSYSTEM.md) and [docs/engineering/research/NUNO_MADURO_PRACTICES.md](docs/engineering/research/NUNO_MADURO_PRACTICES.md).

## 9. Test Strategy
- Run `python3 scripts/engineering-os/validate.py` (valid repo must pass).
- Run `python3 scripts/engineering-os/test_validator.py` (positive check + deliberately malformed fixture checks must pass).
- Run `python3 run_fake.py` and `python3 eval/run_eval.py` (existing baseline must remain green).
- Validate `tools/prod-cutover.sh` syntax (`bash -n tools/prod-cutover.sh`) and confirm zero hardcoded private paths/DB/domains.
- Verify `archive/pre-rebuild-v1` tag restorability (`git archive`).
- Run fresh independent read-only subagent comprehension verification (zero conversation context).
- Verify both GitHub Actions workflows (`engineering-os.yml` and `ci.yml`) pass on pushed branch `m0/engineering-os`.

## 10. Implementation Evidence
*Populated in final M0 batch with exact executed command outputs, commit hashes, fresh-agent verification result, and CI run IDs.*

## 11. Open Questions
- Confirm the 5 `OPEN` business policies in `INTENT.md` §8 remain deferred to M1 start.
- Confirm whether `m0/engineering-os` should be merged into `main` upon M0 approval.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Independent review of M0 Engineering OS, 5 skills, research Adopt/Reject/Defer decisions, validator + CI, and fresh-agent verification (M0 criteria #27–#28).
- **Topu (Product Owner):** Formal M0 completion approval (M0 criterion #29) and permission to proceed to M1.
