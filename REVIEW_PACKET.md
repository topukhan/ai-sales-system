# Review Packet — R0: design documents for v2

## 1. Objective
Turn the approved [v2 review](docs/reviews/V2_ARCHITECTURE_REVIEW.md) into binding rules and testable criteria before any R1 coding.

## 2. Business Context
Topu decided Q1–Q8 on 2026-12-28. They change P02 and P04 and add one goal to INTENT.

## 3. Requirements
From the Reviewer's verdict of 2026-12-28: ADR 0010 and 0011; amend P02, P04, INTENT 3 and ADR 0007–0009; correct false PASS marks; make every failure a testable criterion, including same-moment and stale-state cases.

## 4. Proposed Changes
| Batch | Files |
|---|---|
| New ADRs | [0010](docs/decisions/0010-sales-turn-tools-and-order-authority.md), [0011](docs/decisions/0011-reliable-inbound-and-outbound-messages.md) |
| Amended rules | `INTENT.md`, `BUSINESS_RULES.md`, ADR 0007–0009, `CRITICAL_FLOWS.md`, `M1_PHASE_A_DESIGN.md` |
| Criteria | [V2_ACCEPTANCE_CRITERIA.md](docs/engineering/V2_ACCEPTANCE_CRITERIA.md) (117), `GOLDEN_TEST_SPECS.md`, `QUALITY_STRATEGY.md` |
| Corrections | [Gate report §0](docs/project/M2_RELEASE_GATE_REPORT.md), readiness report, runbook, roadmap, state files |

## 5. Affected Modules
Documents only. No product code, migration or test changed.

## 6. Architectural Implications
AI proposes, services execute, the server states the facts. The database is the record and the queue only speeds it up.

## 7. Risks
High-risk area (orders, payments, webhooks), so independent review is required. The text check on AI replies has a known limit (ADR 0010 §4).

## 8. Research References
Meta: Messenger [message echoes](https://developers.facebook.com/docs/messenger-platform/reference/webhook-events/message-echoes) return `metadata`; WhatsApp [status events](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/status) return `biz_opaque_callback_data`. Read through search results, not tested on a real account.

## 9. Test Strategy
A PASS starts at a public entry point and asserts what the customer or merchant receives. Same-moment tests use two database connections.

## 10. Implementation Evidence
- **Implemented:** documents only.
- **Tests written / executed for the criteria:** none.
- **Executed and passed:** `validate.py`, `test_validator.py`.
- **Independently reviewed:** No. **UI changes / Deployed:** No / No.

## 11. Open Questions
For the Reviewer. Each has a chosen default in the ADRs:
1. **Changed from the approved report:** when sending finally fails, the chat is flagged for the merchant but **not** locked to `HUMAN`. One expired page token would otherwise lock every chat (ADR 0011 §4).
2. A send that times out without evidence is repeated once. A rare duplicate is preferred to silence (ADR 0011 §3).
3. Encrypted webhook content is kept 7 days, or 30 days after permanent failure (ADR 0011 §1).
4. An unanswered merchant question has no automatic apology; only its age is shown. P03 covers whole-chat handoffs only (ADR 0010 §5).

## 12. Required Approvals
- **Reviewer:** R0 documents, the four points above, and permission to start R1.
- **Topu:** nothing new. Merge and deploy stay unauthorized.
