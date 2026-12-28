# Review Packet — R1: foundation and setup

## 1. Objective
Give v2 its own database, protected access and a setup the merchant can finish alone, before Messenger, AI and orders are rebuilt.

## 2. Business Context
Topu's decisions Q1–Q8. Any AI key is accepted unchecked, the advance rule is per shop, and nothing is taken over from v1.

## 3. Requirements
`AC-R1-01` to `AC-R1-14` in [V2_ACCEPTANCE_CRITERIA.md](docs/engineering/V2_ACCEPTANCE_CRITERIA.md), within the scope the Reviewer authorized.

## 4. Proposed Changes
| Commit | Content |
|---|---|
| `7c01932` | v1/v2 switch, wrong-database guard, neutral names, CI on two databases |
| `f48c0c5` | Last owner, member removal, invitations, audit after rollback, access tests |
| `5f0eaef` | Create a business, setup, secrets, setup status, external catalog off, setup page |

## 5. Affected Modules
Tenancy, Audit, Setup (new), Channels (settings only), Http, migrations, CI. Orders, payments and chats changed only in how a refusal is audited.

## 6. Architectural Implications
One lock order (tenant, shop, invitation, membership, conversation, order). `AuditedTransaction` refuses to start inside a plain transaction, because its audit row could be lost.

## 7. Risks
High-risk area (access, secrets), so independent review is required. The known gaps are in the [R1 report](docs/project/R1_REPORT.md).

## 8. Research References
None new.

## 9. Test Strategy
Public entry points, two real processes for same-moment cases, and a protection removed for each to see its test fail.

## 10. Implementation Evidence
- **Implemented / tests written:** yes, all 14 criteria.
- **Tests executed and passed:** v2 288/288 on both databases, v1 166/166, `validate.py`, `test_validator.py`.
- **Tests failed:** none. **Partly met:** AC-R1-05.
- **Not tested:** real Gemini, Meta, WhatsApp, SMTP.
- **Independently reviewed:** No. **Deployed:** No.

## 11. Open Questions
The four choices in the [R1 report](docs/project/R1_REPORT.md), and the two new criteria AC-R2-31 and AC-R2-32.

## 12. Required Approvals
- **Reviewer:** R1, merging it to `v2`, and permission to start R2.
- **Topu:** nothing now. Merge to `main` and deploy stay unauthorized.
