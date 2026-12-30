# Review Packet — R4: orders and payments in chat

## 1. Objective
A customer orders by chat, the server states every amount, a person approves.

## 2. Business Context
Topu's order decisions ([R4_PLAN §8](docs/project/R4_PLAN.md)). Topu accepted the ten choices of the [report](docs/project/R4_REPORT.md); in website chats the customer must confirm before a total counts as seen.

## 3. Requirements
`AC-R4-01` to `AC-R4-31` in [V2_ACCEPTANCE_CRITERIA.md](docs/engineering/V2_ACCEPTANCE_CRITERIA.md), [R4_PLAN.md](docs/project/R4_PLAN.md), [ADR 0009](docs/decisions/0009-orders-identity-payments-and-external-sync.md), [ADR 0010](docs/decisions/0010-sales-turn-tools-and-order-authority.md).

## 4. Proposed Changes
Branch `r4/chat-orders`, code `c4801ae`, batches B1–B9 and the fixes listed in [R4_REPORT.md](docs/project/R4_REPORT.md).

## 5. Affected Modules
Orders, AI tools and replies, Conversations, merchant routes and screens, one new migration (`2026_12_29_000004`).

## 6. Architectural Implications
The AI proposes, order services execute, the server writes every amount. No change in the turn or tool core (AC-R4-31).

## 7. Risks
High (orders and payments). Meta's quick replies and picture hosts are assumptions. A model can take or miss a yes.

## 8. Research References
R4_PLAN §10: Meta's rules are known only from search results.

## 9. Test Strategy
Public entry points, same-moment tests with two processes, stand-ins for Meta and Gemini, an opt-in real-model run.

## 10. Implementation Evidence
- **Implemented / tests written:** yes.
- **Tests executed and passed:** platform 1242 on MySQL 8.4 and MariaDB 10.11, v1 166/166, type check (at `c4801ae`).
- **Real model:** 15 of 27 ordering cases judged (12 expected, 3 not), 12 stopped by the provider's limit. [Raw results](docs/project/evidence/R4_ordering_run1.jsonl).
- **Not tested:** real Facebook page, WhatsApp, `npm run build` locally.
- **Independently reviewed:** by fresh AI agents, not a person. The second review found three of the seven fixes partial; fixed in `c4801ae`, not reviewed again. **Deployed:** No.

## 11. Open Questions
The Reviewer's conditions: complete the ordering run; independent review of the seven fixes after the corrections.

## 12. Required Approvals
- **Reviewer:** conditionally approved; confirms the conditions.
- **Topu:** merge to `v2` or `main` and any deploy are not authorized.
