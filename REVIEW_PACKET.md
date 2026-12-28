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
- **Tests executed and passed:** v2 526/526 on MySQL 8.4 and MariaDB 10.11, v1 166/166, `validate.py`, `test_validator.py`.
- **Tests failed:** none. **Depends on a choice:** AC-R2-11, AC-R2-35.
- **Not tested:** real Meta, Gemini, WhatsApp, SMTP. B3 on PHP 8.4 and MariaDB 11.8.
- **Independently reviewed:** No. **Deployed:** No. `bfb4453` (B1, B2) is installed for a test on `test-sales`.

## 11. Open Questions
The three choices for the Reviewer in the [R2 report](docs/project/R2_REPORT.md).

## 12. Required Approvals
- **Reviewer:** R2, merging it to `v2`, and permission to start R3.
- **Topu:** the three choices in the report, none blocks the review. Merge to `main` and deploy stay unauthorized.
