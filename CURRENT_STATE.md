# Current State (`CURRENT_STATE.md`)

> Authoritative project state. Older history: [HANDOFF.md](docs/project/HANDOFF.md) and Git.

- **Last updated:** 2026-12-29
- **Current milestone:** v2 rebuild plan, nodes R0–R8 ([ROADMAP](docs/project/ROADMAP.md))
- **Current phase:** **R4 — orders in chat**, authorized by the Reviewer on 2026-12-29, being designed on `r4/chat-orders`. R3 (B1–B4) is accepted, with the residual points in [R3_B4_RESULTS.md](docs/project/R3_B4_RESULTS.md); it is not merged. R2 is in `v2` (`e9f5e0d`); AC-R2-36 still open.
- **Active branch:** `r4/chat-orders` (from `r3/ai-catalog`). `v2` holds R0–R2. `main` is untouched at `c5cfc0a`.
- **Last verified commit:** `53ce054`
- **UI changes:** Yes, a minimal merchant setup page and inbox. **Production changes:** No

## Completed Work
- M0 and M1: approved and merged to `main`.
- M2 to `88ef574`: built, **not release-ready**. See [gate report §0](docs/project/M2_RELEASE_GATE_REPORT.md).
- [v2 architecture review](docs/reviews/V2_ARCHITECTURE_REVIEW.md) and R0 documents: approved by the Reviewer. Topu decided Q1–Q8.
- R1 (approved): v1 and v2 separated, access protected, invitations, audit of refused changes, full setup in the app. See [R1 report](docs/project/R1_REPORT.md).

## Active Work
- R3 so far: products, CSV and search (B1); AI with the merchant's own key and real tools (B2); checks on what the AI says, questions to the merchant, outages (B3).
- R2: review. Topu tests `bfb4453` (without B3) on `test-sales` with a real page.

## Pending Work
- R3 report and review.
- R4 to R6, then R8. R7 comes after the first release.
- Topu decides before R8, not blocking now: email (SMTP) provider, backup retention, alert destination, cutover window.
- Decided by Topu on 2026-12-29: the order of the nodes stays. Screens built until then only have to work; all of them are redesigned in R8 (AC-R8-05, 06), with no compromise on UI or architecture. New screens stay separate from server logic, so that the redesign changes no rules.

## Blockers
- Release: AC-R3-06 and AC-R4-10 are release blockers. AC-R2-36 blocks the first real merchant. AC-R1-05 stays outstanding until both pass.
- Merge to `main`, deploy and cutover: not authorized. Topu's explicit approval is required.

## Known Risks
- Known gaps are listed in the [R1](docs/project/R1_REPORT.md) and [R2](docs/project/R2_REPORT.md) reports.
- An AI can still phrase something false that no check catches (ADR 0010 §4). R3 measures it with a real model.
- Real Gemini, Meta and WhatsApp accounts have never been tested with v2.
- A v1 server that gets this code must set `APP_LEGACY_V1=true`, or it starts as v2.
- See also [RISKS.md](docs/project/RISKS.md).

## Repository vs Runtime State
- **Repository:** v1 is still the only version that takes a chat order. v2 sends to Messenger, tried only with a stand-in for Meta.
- **Runtime:** `test-sales` runs v2 at `bfb4453` for a test since 2026-12-28 (installed by Muse, `AUTO_REPLY=off`). `sales` untouched. v1 of `test-sales` is kept for the way back.

## Verification Evidence
- R3 at `53ce054`: v2 805/805 on MySQL 8.4 and MariaDB 10.11; v1 166/166; type check. The model and Meta were stand-ins. Not reviewed independently.
- At `74821a6`: v2 527/527 on MySQL 8.4 and MariaDB 10.11; v1 166/166; inbox and setup in Chromium at 360 px and 1280 px.
- R2 criteria: AC-R2-01 to 35 have passing tests. AC-R2-36 (guided Meta login) is not built and blocks the first real merchant. AC-R1-05 partly.
- **Independent review:** R1 approved with conditions. R2 approved with conditions, second look pending.

## Next Action
1. Reviewer answers on B4; then the R3 report and review. The points to confirm are listed under B3 in the plan.
2. Topu deletes the Gemini test key.
3. Topu's test with a real page; what it shows is fixed in R2.
