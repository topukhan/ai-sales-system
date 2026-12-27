# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A APPROVED; Phase B1 APPROVED; Phase B2 submitted**)
- **Current phase:** M1 Phase B — **Batch B2** (`ADR 0007`: Conversation, Handoff & AI Safeguards) authored on `m1/phase-b-design`; **B3+ paused until B2 verification/review** (**M2 NOT authorized**)
- **Active branch:** `m1/phase-b-design` (branched from approved `m1/phase-a-design` at `f9b38e1`; `main` untouched at `d5c4ba0`)
- **Last verified commit:** `d0890f2` on `m1/phase-b-design` — both GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` `52061657522`, `ci` `52061657528`); `main` verified green at `d5c4ba0` (`51950128439`, `51950128335`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/*`, `tools/*`, `.github/*`, or legacy Python; zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26):** APPROVED (#1–#29) & merged to `main` (`abed743` / `d5c4ba0`).
- **M1 Phase A (`f9b38e1`):** APPROVED by Reviewer ChatGPT on 2026-12-27; Phase B authorized.
- **M1 Phase B1 (`b62aace`, `d0890f2`, CI PASS `52061657522` & `52061657528`):** **APPROVED** by Reviewer ChatGPT on 2026-12-27 (`ADR 0006` marked `Accepted`).
- **M1 Phase B2 — Conversation, Handoff & AI Safeguards (`ADR 0007`):**
  - Authored [ADR 0007](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md): shared 3-channel conversation core, explicit allowlist transitions under `lockForUpdate`, `HUMAN` blocks AI (`P02`), pre-send recheck abort on takeover/close, `P03` timeout no auto-AI & single idempotent apology (`handoff_apology:{conv}:{ep}`), `D3` minimal inbox visibility, tenant/shop scoping + sanitized audit events, and deterministic test specs (`CH-01`–`CH-10`).
  - Marked `ADR 0006` `Accepted` and registered `ADR 0007` in [docs/decisions/README.md](docs/decisions/README.md).

## Active Work
- Verifying B2 locally + in GitHub Actions CI on `m1/phase-b-design` and posting B2 reply page under Notion **Agent Relay** before starting B3.

## Pending Work (Paused Until B2 Tests + Review Pass)
- **M1 Phase B3+:** Remaining Phase B ADRs (Customer Identity/Attribution, Orders/Payments/External Sync, `laravel/ai` & Vue Router/Inertia M1 evaluation), `CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`, and final M1 exit review packet — sequenced per Reviewer authorization.
- **M2+ (NOT AUTHORIZED):** Technical foundation & product implementation.

## Blockers
- **M1 Phase B3 paused on:** B2 local/CI tests passing and Reviewer ChatGPT approval of B2 (`ADR 0007`).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md), [ADR 0006](docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md), and [ADR 0007](docs/decisions/0007-conversation-handoff-and-ai-safeguards.md) (in-flight AI takeover race, concurrent timeout apology race, closed-chat reopen edge cases).

## Repository vs Runtime State
- **Repository state:** `main` untouched at `d5c4ba0`; approved Phase A on `m1/phase-a-design` (`f9b38e1`); accepted B1 + proposed B2 on `m1/phase-b-design`; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` v1 and legacy Python untouched.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **Approved B1 (`d0890f2`) CI:** BOTH SUCCEEDED (`engineering-os` `52061657522`, `ci` `52061657528`).
- **Phase B2 local checks:** Executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6); GitHub Actions CI run IDs posted on Notion Agent Relay upon push.
- **Independent review:** Phase A & B1 APPROVED; B2 (`ADR 0007`) awaits Reviewer approval before B3.

## Next Action
1. Run local checks, push B2 on `m1/phase-b-design`, and verify green GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
2. Post concise B2 summary as a new named child page under Notion **Agent Relay** for Reviewer sign-off before B3.
