# Current State (`CURRENT_STATE.md`)

> Authoritative project state. Older history: [HANDOFF.md](docs/project/HANDOFF.md) and Git.

- **Last updated:** 2026-12-28
- **Current milestone:** v2 rebuild plan, nodes R0–R8 ([ROADMAP](docs/project/ROADMAP.md))
- **Current phase:** **R2 — Messenger in and out**, authorized on 2026-12-28. Plan: [R2_PLAN.md](docs/project/R2_PLAN.md).
- **Active branch:** `r2/messenger-delivery`. `v2` holds approved R0 and R1. `main` is untouched at `c5cfc0a`.
- **Last verified commit:** `5f0eaef`
- **UI changes:** Yes, a minimal merchant setup page. **Production changes:** No

## Completed Work
- M0 and M1: approved and merged to `main`.
- M2 to `88ef574`: built, **not release-ready**. See [gate report §0](docs/project/M2_RELEASE_GATE_REPORT.md).
- [v2 architecture review](docs/reviews/V2_ARCHITECTURE_REVIEW.md) and R0 documents: approved by the Reviewer. Topu decided Q1–Q8.
- R1 (approved): v1 and v2 separated, access protected, invitations, audit of refused changes, full setup in the app. See [R1 report](docs/project/R1_REPORT.md).

## Active Work
- R2 in three batches.

## Pending Work
- R3 to R6, then R8. R7 comes after the first release.
- Topu decides before R8, not blocking now: email (SMTP) provider, backup retention, alert destination, cutover window.
- Decided by Topu on 2026-12-29: the order of the nodes stays. Screens built until then only have to work; all of them are redesigned in R8 (AC-R8-05, 06), with no compromise on UI or architecture. New screens stay separate from server logic, so that the redesign changes no rules.

## Blockers
- Release: AC-R3-06 and AC-R4-10 are release blockers. AC-R1-05 stays outstanding until both pass.
- Merge to `main`, deploy and cutover: not authorized. Topu's explicit approval is required.

## Known Risks
- Six known gaps wait for R2–R4, listed in the [R1 report](docs/project/R1_REPORT.md).
- An AI can still phrase something false that no check catches (ADR 0010 §4). R3 measures it with a real model.
- Real Gemini, Meta and WhatsApp accounts have never been tested with v2.
- A v1 server that gets this code must set `APP_LEGACY_V1=true`, or it starts as v2.
- See also [RISKS.md](docs/project/RISKS.md).

## Repository vs Runtime State
- **Repository:** v1 is still the only version that takes a chat order and sends to Messenger.
- **Runtime:** `test-sales` and `sales` servers untouched.

## Verification Evidence
- At `5f0eaef`: v2 288/288 on MySQL 8.4 and MariaDB 10.11; v1 166/166; setup flow in Chromium at 360 px and 1280 px.
- R1 criteria: 13 of 14 pass, AC-R1-05 partly.
- **Independent review:** the Reviewer approved R1 with conditions.

## Next Action
1. Build R2, tests first, against `AC-R2-01` to `AC-R2-35`.
2. Reviewer approves or corrects R2.
