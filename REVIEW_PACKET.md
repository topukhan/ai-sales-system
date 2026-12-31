# Review Packet — R5 and R6: website chat and WhatsApp

## 1. Objective
A customer can order on a website chat and on WhatsApp, with the same rules as Messenger.

## 2. Business Context
Owner decisions in [R5_R6_PLAN §7](docs/project/R5_R6_PLAN.md). No WhatsApp templates at first; merchants pay Meta.

## 3. Requirements
AC-R5-*, AC-R6-* and AC-R4-19 in [V2_ACCEPTANCE_CRITERIA.md](docs/engineering/V2_ACCEPTANCE_CRITERIA.md), [plan](docs/project/R5_R6_PLAN.md), [ADR 0011](docs/decisions/0011-reliable-inbound-and-outbound-messages.md) with its amendment.

## 4. Proposed Changes
Branch `r5/channels`, diff `e65c755..2087f03`, batches W1–W6 and A1–A5. [Report](docs/project/R5_R6_REPORT.md).

## 5. Affected Modules
Widget endpoints and script, WhatsApp webhook, sender and reports, channel setup screens, order agreement by button, one migration.

## 6. Architectural Implications
Both channels use the same turn, order and outbox services. ADR 0011: a WhatsApp failed report may override sent.

## 7. Risks
High: a public unauthenticated entrance and a second Meta channel. Meta rules are assumptions until a real number.

## 8. Research References
Meta pages on developers.facebook.com, read as summaries only.

## 9. Test Strategy
Public entry points, stand-ins for Meta and Gemini, both databases, Chromium for the widget.

## 10. Implementation Evidence
1467 platform tests (MySQL and MariaDB), 166 v1, type check, validator at `2087f03`. One independent review at the end; two defects fixed, fixes not re-reviewed. Real accounts and devices not tested.

## 11. Open Questions
The Reviewer's conditions: complete the ordering run; independent review of the seven fixes after the corrections.

## 12. Required Approvals
- **Reviewer:** conditionally approved; confirms the conditions.
- **Topu:** merge to `v2` or `main` and any deploy are not authorized.
