# Current State (`CURRENT_STATE.md`)

> Authoritative project state. Older history: [HANDOFF.md](docs/project/HANDOFF.md) and Git.

- **Last updated:** 2026-12-31
- **Current milestone:** v2 rebuild plan, nodes R0–R8 ([ROADMAP](docs/project/ROADMAP.md))
- **Current phase:** **R5 (website chat) and R6 (WhatsApp) are built** on `r5/channels` ([plan](docs/project/R5_R6_PLAN.md), [report](docs/project/R5_R6_REPORT.md)). Reviewer: **not passed** (re-review and real-account evidence asked), not merged, not deployed, never tried on a real website or WhatsApp number.
- **Active branch:** `r5/channels` (from `r4/chat-orders`), code at `0324c14`. `v2` holds R0–R2 (`e9f5e0d`). R3 is accepted and R4 closed (PASS), not merged. `main` is v1, untouched at `c5cfc0a`.
- **Last verified commit:** `0324c14`: 1468 platform tests on MySQL and MariaDB, 166 v1 tests, type check, validator.
- **UI changes:** Yes, merchant setup, inbox and order screens. **Production changes:** No

## Completed Work
- M0 and M1: approved and merged to `main`.
- M2 to `88ef574`: built, **not release-ready**. See [gate report §0](docs/project/M2_RELEASE_GATE_REPORT.md).
- [v2 architecture review](docs/reviews/V2_ARCHITECTURE_REVIEW.md) and R0: approved by the Reviewer. Topu decided Q1–Q8.
- R1 (approved with conditions): v1 and v2 separated, access protected, invitations, audit, full setup in the app. [R1 report](docs/project/R1_REPORT.md).
- R2 (approved with conditions): reliable Messenger in and out. In `v2`. [R2 report](docs/project/R2_REPORT.md).
- R3 (B4 accepted by the Reviewer on 2026-12-29): products, CSV, AI with the merchant's own key and real tools, checks on what the AI says. [Results](docs/project/R3_B4_RESULTS.md).

## Active Work
- R5/R6: waiting for the Reviewer. Owner test on a test site and, later, a real WhatsApp number.
- R4, the Reviewer's conditions:
  1. A controlled real-model ordering validation with no real orders and recorded outputs. **Partly done:** 15 of 27 cases judged (12 expected, 3 not), 12 stopped by the provider's limit. To be completed later.
  2. An independent review of the seven fixes. A second review found three of them partial; fixed in `c4801ae`, not reviewed again.
  3. The owner decides the ten choices. **Done:** Topu accepted them; for website chats the customer must confirm before a total counts as seen (in `c4801ae`).

## Pending Work
- Rest of the ordering run; the fixes for the second review.
- R8 after R5/R6 are accepted. R7 comes after the first release.
- Topu decides before R8, not blocking now: email (SMTP) provider, backup retention, alert destination, cutover window.
- Decided by Topu on 2026-12-29: the order of the nodes stays. Screens built until then only have to work; all of them are redesigned in R8 (AC-R8-05, 06), with no compromise on UI or architecture. New screens stay separate from server logic.

## Blockers
- Release: AC-R3-06 and AC-R4-10 are release blockers. AC-R2-36 (open) blocks the first real merchant. AC-R1-05 stays outstanding until both blockers pass.
- Merge to `main`, deploy and cutover: not authorized. Topu's explicit approval is required.

## Known Risks
- Known gaps are listed in the [R1](docs/project/R1_REPORT.md), [R2](docs/project/R2_REPORT.md) and [R4](docs/project/R4_REPORT.md) reports.
- An AI can still phrase something false that no check catches (ADR 0010 §4).
- v2 has never been tried with a real page for R3 or R4, and never with WhatsApp.
- Meta's picture hosts and quick replies are assumptions until tried with a real page.
- A v1 server that gets this code must set `APP_LEGACY_V1=true`, or it starts as v2.
- See also [RISKS.md](docs/project/RISKS.md).

## Repository vs Runtime State
- **Repository:** `main` is v1. v2 takes chat orders only on `r4/chat-orders`, tried with stand-ins and the partial model run.
- **Runtime (last recorded 2026-12-28/29):** `test-sales` runs v2 at `bfb4453` (R2, without B3) for a test, `AUTO_REPLY=off`. `sales` untouched. v1 of `test-sales` is kept for the way back.

## Verification Evidence
- `c4801ae`: platform 1242 tests passed on MySQL 8.4 and on MariaDB 10.11; v1 166/166; type check clean. Meta and Gemini were stand-ins.
- Ordering run 1 against `gemini-3.5-flash-lite`: [raw results](docs/project/evidence/R4_ordering_run1.jsonl), judged by the harness only.
- R2 criteria: AC-R2-01 to 35 have passing tests. AC-R2-36 is not built. AC-R1-05 partly.
- **Independent review:** R4 reviewed twice by fresh AI agents, not by a person.

## Next Action
1. Finish the fixes of the second review and run the full tests.
2. Complete the ordering run; the Reviewer confirms the conditions.
3. Topu's test with a real page on `test-sales` ([what R4 needs](docs/operations/V2_TEST_SERVER.md)).
