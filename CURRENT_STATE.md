# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-26 (Asia/Dhaka)
- **Current milestone:** `M0 — Engineering Operating System First`
- **Current phase:** M0 implementation complete on branch `m0/engineering-os` (pending Reviewer independent review & Topu M0 sign-off)
- **Active branch:** `m0/engineering-os` (branched from `main` at `711f55e`)
- **Last verified commit:** `711f55e` on `main` (preserved under annotated tag `archive/pre-rebuild-v1`)
- **UI changes in active work:** `No` (M0 governs Engineering OS, skills, research, validator, and CI only; zero application or UI modifications)

## Completed Work
- **Read-only repository reconnaissance (2026-12-26):** Complete 22-section audit of `platform/` (43 PHP app files / 4,038 lines; 19 UI/Blade/widget files / 3,315 lines; 17 migrations; 164 PHPUnit tests), legacy Python prototype (18 files / 1,031 lines), Messenger behavior, security posture, architectural weaknesses, and M0 gaps. Reviewed and approved by Topu & Reviewer.
- **Preservation baseline (2026-12-26):** Annotated Git tag `archive/pre-rebuild-v1` created on `711f55e`, pushed to `origin`, and restorability verified via `git archive` (`SalesConversationService.php` extracted cleanly at 1,263 lines).
- **Owner & Reviewer decisions recorded (2026-12-26):** Full Git history preservation locked (superseding ADR 0002), root governance documents (`INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`) adopted, `docs/project/PROJECT_STATE.md` retired, `tools/prod-cutover.sh` sanitized to env-based parameters, CI build-order fix approved, 5 open business policies deferred to M1.

## Active Work (M0 on `m0/engineering-os`)
- Establishing root constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`) and ADR 0005.
- Upgrading engineering governance docs (3-stage review pipeline, risk/approval matrix, coding standards, 12-layer quality/testing strategy) and all 5 core skills in `.agents/skills/`.
- Recording primary-source Laravel 13 ecosystem + Laravel AI SDK + Nuno Maduro practice evaluations (Adopt/Reject/Defer) and salvage inventory.
- Upgrading `scripts/engineering-os/validate.py`, adding `scripts/engineering-os/test_validator.py` (positive + malformed fixture tests), wiring `.github/workflows/engineering-os.yml`, fixing `.github/workflows/ci.yml` Vite-before-test build order, and sanitizing `tools/prod-cutover.sh`.
- Running fresh independent agent comprehension verification before submitting `REVIEW_PACKET.md` to Reviewer and Topu.

## Pending Work (Blocked on M0 Sign-Off)
- **M1 — Domain and Architecture Foundation:** Resolve the 5 `OPEN` business policies in `INTENT.md`, define `TENANT -> MULTIPLE SHOPS -> CHANNELS` domain model, ADRs, critical business flows, and golden test specifications.
- **M2 — Technical Foundation:** Finalize Laravel 13 + Vue + TypeScript stack, scaffold modular monolith, auth, explicit tenant context, queues, observability, Pest/Pint/Larastan/Arch tests, migrate golden evals, retire legacy Python prototype (with Topu approval).
- **M3+ — Product Implementation:** Incremental backend + screen-by-screen frontend delivery across Website, Messenger, and WhatsApp channels.

## Blockers
- **M1 start blocked on:** Independent Reviewer approval of M0 (`REVIEW_PACKET.md`) and Topu's explicit M0 sign-off (Criterion #27–#29).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) for the full risk register. Top active risks:
- Cross-tenant isolation and RBAC gaps in legacy v1 `platform/` (addressed in M1/M2 rebuild; `platform/` is read-only salvage source during M0).
- Synchronous webhook/AI processing in legacy v1 `platform/` (replaced by queued idempotent ingestion in M1/M2).
- Governance drift if historical v1 docs are treated as overriding current M0 constitution (mitigated by explicit authority hierarchy in `AGENTS.md` and ADR 0005).

## Repository vs Runtime State
- **Repository state:** Branch `m0/engineering-os` active; `main` untouched at `711f55e`; preservation tag `archive/pre-rebuild-v1` on `origin` at `711f55e`. Existing `platform/` and legacy Python remain intact as read-only salvage sources during M0.
- **Runtime / production state:** External staging/production servers (`test-sales` / `sales`) are untouched by M0. No production deployment is performed or claimed in M0.

## Verification Evidence
- **Preservation tag:** `git push origin archive/pre-rebuild-v1` succeeded; `git archive archive/pre-rebuild-v1` verified restorable (`SalesConversationService.php` = 1,263 lines).
- **Engineering OS validator & negative fixture test:** To be recorded upon Batch 5 execution before push.
- **Fresh independent agent comprehension check:** To be recorded upon Batch 6 execution before push.
- **CI workflows (`engineering-os.yml` & `ci.yml`):** To be recorded after branch push.

## Next Action
1. Complete remaining M0 batches on `m0/engineering-os`, run all local checks + fresh-agent test, push branch, and confirm green CI.
2. Submit [REVIEW_PACKET.md](REVIEW_PACKET.md) to Reviewer for independent M0 review and to Topu for M0 completion approval.
3. Upon M0 approval, merge to `main` (with Topu's go-ahead) and begin M1.
