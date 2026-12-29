# Review Packet — R2: Messenger in and out

## 1. Objective
A Messenger message is never lost, gets one answer, and the merchant sees what happened to it, also when the queue, the database, a worker or Meta fails.

## 2. Business Context
Topu's decisions Q1–Q8. Nothing automatic reaches a customer unless switched on. Topu tests B1 and B2 on `test-sales` with a real page.

## 3. Requirements
`AC-R2-01` to `AC-R2-35` in [V2_ACCEPTANCE_CRITERIA.md](docs/engineering/V2_ACCEPTANCE_CRITERIA.md), [ADR 0011](docs/decisions/0011-reliable-inbound-and-outbound-messages.md), [R2 plan](docs/project/R2_PLAN.md).

## 4. Proposed Changes
| Commit | Content |
|---|---|
| `07d7a15` | Strict TypeScript check required in CI |
| `00679aa` | B1: encrypted events, jobs by ID, sweep every minute, one reply per turn, erasure |
| `d53e5c8` | B2: outbox, Messenger sending, echoes and reports, 24-hour window, page ownership |
| `8ce8960` | B3: handoff notice and apology, heartbeats, rights read again under the lock, freed chats, inbox |
| `74821a6` | Reviewer's decision: nothing automatic leaves while automatic replies are off |

## 5. Affected Modules
Messaging and Deliveries (new), Conversations, Channels, Setup, Tenancy (freed chats), Audit, Infrastructure/Meta (new), migrations, CI. Orders and payments: not changed.

## 6. Architectural Implications
The database is the record, the queue only makes it faster. One `Outbox` creates every message that leaves. Lock order: tenant, identity, chat, delivery.

## 7. Risks
High-risk area (customer messages, tokens), so independent review is required. The largest risk: Meta behaves differently from the stand-in. Unknown answers are shown and never repeated.

## 8. Research References
Meta's documentation, listed in the [R2 plan](docs/project/R2_PLAN.md). Read through search results only.

## 9. Test Strategy
Public entry points, real processes that are killed at each step, two processes for same-moment cases, and protections removed to see the tests fail.

## 10. Implementation Evidence
- **Implemented / tests written:** yes, all 35 criteria.
- **Tests executed and passed:** v2 527/527 on MySQL 8.4 and MariaDB 10.11, v1 166/166, `validate.py`, `test_validator.py`.
- **Tests failed:** none.
- **Not tested:** real Meta, Gemini, WhatsApp, SMTP. B3 on PHP 8.4 and MariaDB 11.8.
- **Independently reviewed:** conditionally approved on 2026-12-29; the four decisions are applied, a second look is asked for. **Deployed:** No. `bfb4453` (B1, B2) is installed for a test on `test-sales`.

## 11. Open Questions
None. The four decisions of the Reviewer are in the [R2 report](docs/project/R2_REPORT.md).

## 12. Required Approvals
- **Reviewer:** R2 after the corrections, and merging `r2/messenger-delivery` to `v2` (not to `main`).
- **Topu:** the choices in the report, none blocks the review. Merge to `main` and deploy stay unauthorized.

## R4 built, waiting for review (2026-12-30)

Branch `r4/chat-orders`, code `731d79b`. Evidence, open points and choices to confirm: [R4_REPORT.md](docs/project/R4_REPORT.md). Next: Reviewer verdict, then a real-page test on `test-sales`. No merge or production without authorization.
