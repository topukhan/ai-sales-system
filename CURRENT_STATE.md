# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A & B1–B4 APPROVED; B5 & M1 Exit Review submitted**)
- **Current phase:** M1 Phase B — **Batch B5** (Channel Integration `CRITICAL_FLOWS.md`, unified `GOLDEN_TEST_SPECS.md`, M1 stack evaluation, and M1 Exit `REVIEW_PACKET.md`) complete on `m1/phase-b-design`; **awaiting Reviewer M1 Exit Approval & Topu M1 Sign-Off** (**M2 NOT authorized**)
- **Active branch:** `m1/phase-b-design` (branched from approved `m1/phase-a-design` at `f9b38e1`; `main` untouched at `d5c4ba0`)
- **Last verified commit:** `f32c8c0` on `m1/phase-b-design` — both GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` `52065449246`, `ci` `52065449263`); `main` verified green at `d5c4ba0` (`51950128439`, `51950128335`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/*`, `tools/*`, `.github/*`, or legacy Python; zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26):** APPROVED (#1–#29) & merged to `main` (`abed743` / `d5c4ba0`).
- **M1 Phase A (`f9b38e1`):** APPROVED (`P01–P08`, `D1–D3`, domain & state baseline).
- **M1 Phase B1–B4 (All APPROVED & `Accepted` — kept intact):**
  - `B1` ([ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md)) — Tenancy hierarchy, 25-table MySQL 8.x composite FKs, fail-closed context, D2/P08 Role×Scope matrix, worker `finally` reset, `NT-01`–`NT-08`.
  - `B2` ([ADR 0007](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md)) — Shared conversation/handoff core, `HUMAN` blocks AI, pre-send recheck abort, P03 timeout no auto-AI & single idempotent apology, D3 minimal inbox, `CH-01`–`CH-10`.
  - `B3` ([ADR 0008](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md)) — Policy grounding, ambiguous refund->handoff, AI no payment verify, server-bound tool allowlist, fail-closed unknown + post-output guard, auditable `ShopPolicy`, `PA-01`–`PA-10`.
  - `B4` ([ADR 0009](docs/decisions/0009-orders-identity-payments-and-external-sync.md)) — P05 phone primary + conversation ID + duplicate warning, P04 payment proof vs Owner/Admin verify, P07 cancel-only, D1/P06 external authoritative sync + stale guard, `OS-01`–`OS-10`.
- **M1 Phase B5 — Channel Integration, Golden Specs & M1 Exit Package (incl. Reviewer Flow C Fix):**
  - Authored & updated [CRITICAL_FLOWS.md](docs/architecture/CRITICAL_FLOWS.md) (thin Website/Messenger/WhatsApp adapters -> one shared sales core, end-to-end sequences preserving B1–B4, Flow C strict `source_version` precedence so timestamp skew never rejects a higher version, and M1 stack evaluation for `laravel/ai` & Inertia.js v2).
  - Authored [GOLDEN_TEST_SPECS.md](docs/engineering/GOLDEN_TEST_SPECS.md) (Channel tests `CI-01`–`CI-08`, full 7-safeguard traceability across 46 deterministic specs, and 164 v1 PHPUnit + 6 Python eval salvage map).
  - Marked `ADR 0009` `Accepted` in [docs/decisions/README.md](docs/decisions/README.md) and prepared M1 Exit [REVIEW_PACKET.md](REVIEW_PACKET.md).

## Active Work
- Verifying Flow C fix locally + in GitHub Actions CI on `m1/phase-b-design` and resubmitting M1 Final Review on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Blocked — M2 NOT Authorized Yet)
- **M1 Sign-Off & Merge:** Reviewer M1 final approval + Topu M1 exit sign-off & merge approval (`m1/phase-b-design` -> `main`).
- **M2 — Technical Foundation (NOT AUTHORIZED):** `laravel/ai` spike behind `AiGatewayContract`, Laravel 13 + Inertia/Vue modular monolith scaffold, MySQL 8.x composite FK migrations, auth/D2 Policies, queues, CI executing all 46 M1 specs (`NT`, `CH`, `PA`, `OS`, `CI`), golden eval migration, legacy Python retirement (with Topu approval).
- **M3+ — Product Implementation (NOT AUTHORIZED).**

## Blockers
- **M1 exit & M2 start blocked on:** Reviewer ChatGPT final M1 approval on Flow C fix commit and explicit **Topu M1 sign-off + M2 authorization**.

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) and ADRs `0006–0009` (MySQL 8.x composite FK CI requirement, Meta/WhatsApp 24h window expiry, `laravel/ai` BYOK spike before M2 lock).

## Repository vs Runtime State
- **Repository state:** `main` untouched at `d5c4ba0`; approved Phase A on `m1/phase-a-design` (`f9b38e1`); complete M1 Phase B (B1–B5 + Flow C fix) on `m1/phase-b-design`; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` v1 and legacy Python untouched.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **Prior B5 (`f32c8c0`) CI:** BOTH SUCCEEDED (`engineering-os` `52065449246`, `ci` `52065449263`).
- **Flow C fix local checks:** Executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6, `git diff main --stat` confirming zero app/UI/prod changes); GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** Phase A & B1–B4 APPROVED; B5 Flow C fix awaits Reviewer final M1 approval & Topu sign-off.

## Next Action
1. Run local checks, push B5 on `m1/phase-b-design`, and verify green GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line history for **B5 & M1 Final Review**.
