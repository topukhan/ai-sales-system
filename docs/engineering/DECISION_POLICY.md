# Decision Policy & Authority Hierarchy

## Authority Roles
- **Topu (Product Owner):** Final authority on product vision, business rules, pricing/COD/advance policy, priorities, feature scope, high-risk/irreversible actions, and milestone completion approval. Not expected to decide routine technical details.
- **Reviewer (Architecture Authority):** Owns architecture review, engineering standards, module boundaries, significant implementation plans, and significant diff reviews. Cannot override Topu's business decisions.
- **Primary Agent (Implementer):** Autonomous on normal, reversible technical decisions within approved architecture and business rules. Prepares technical evidence, research, plans, code, tests, docs, and review packets.

## Authority Conflict Resolution
- Business questions go to **Topu**.
- Architectural questions go to **Reviewer**.
- Present factual evidence and alternatives before recommendations: (1) Issue, (2) Why it matters, (3) Recommendation, (4) Alternatives, (5) Whether approval is required.
- Never silently resolve a genuine conflict between authorities or between conflicting documents.

## Always Requires Explicit Topu Approval
- Business policy, pricing, refund/return, handoff SLA, or data-retention rules.
- Destructive or irreversible migrations / data operations.
- Production secrets, access changes, or production deployments/cutovers.
- External account connections/disconnections or third-party executable skill scripts.
- Milestone completion sign-off (M0, M1, M2, M3+).
- Commits must always be authored and committed solely as `topukhan <topukhan735@gmail.com>` with no co-author trailers.
