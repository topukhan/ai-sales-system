# Current State (`CURRENT_STATE.md`)

> Authoritative project state. Older history: [HANDOFF.md](docs/project/HANDOFF.md) and Git.

- **Last updated:** 2026-12-28
- **Current milestone:** v2 rebuild plan, nodes R0–R8 ([ROADMAP](docs/project/ROADMAP.md))
- **Current phase:** **R0 — design documents**, submitted for Reviewer approval. No coding is authorized.
- **Active branch:** `claude/eager-galileo-qornzp` (from M2 `88ef574`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `760968f` (CI `engineering-os` and `ci` passed). R0 commits come after it.
- **UI / Prod changes:** `No`

## Completed Work
- M0 and M1: approved and merged to `main`.
- M2 to `88ef574`: built, **not merged, not release-ready**. See [gate report §0](docs/project/M2_RELEASE_GATE_REPORT.md).
- [v2 architecture review](docs/reviews/V2_ARCHITECTURE_REVIEW.md): Reviewer approved with conditions on 2026-12-28. Topu decided Q1–Q8.
- R0 documents: [ADR 0010](docs/decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](docs/decisions/0011-reliable-inbound-and-outbound-messages.md), amended INTENT, P02, P04 and ADR 0007–0009, corrected M2 claims, [acceptance criteria](docs/engineering/V2_ACCEPTANCE_CRITERIA.md).

## Active Work
- Waiting for the Reviewer on R0.

## Pending Work
- R1 to R6, then R8. R7 comes after the first release.
- Topu decides before R8, not blocking now: email (SMTP) provider, backup retention, alert destination, cutover window, final UI design pass.

## Blockers
- R1 coding: Reviewer approval of R0.
- Merge, deploy and cutover: not authorized. Topu's explicit approval is required.

## Known Risks
- An AI can still phrase something false that no check catches (ADR 0010 §4). R3 measures it with a real model.
- Real Gemini, Meta and WhatsApp accounts have never been tested with v2.
- See also [RISKS.md](docs/project/RISKS.md).

## Repository vs Runtime State
- **Repository:** v1 is still the only version that takes a chat order and sends to Messenger.
- **Runtime:** `test-sales` and `sales` servers untouched.

## Verification Evidence
- At `88ef574`: M2 39/39 on MySQL 8.4 and MariaDB 10.11; v1 164/164; 17 probes reproduced defects those suites miss.
- R0 is documents only: Engineering OS validator and its tests. **No acceptance criterion has a test yet.**
- **Independent review:** the v2 review is approved with conditions; the R0 documents are not yet reviewed.

## Next Action
1. Reviewer approves or corrects R0.
2. Then R1 starts, tests first, against `AC-R1-01` to `AC-R1-14`.
