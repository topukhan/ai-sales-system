# Review Packet Template

Copy this structure into root `REVIEW_PACKET.md` for every medium/high-risk task or milestone review. A fresh independent reviewer must be able to review the task without access to the original conversation.

## 1. Objective
One-to-three sentence statement of the task or milestone objective.

## 2. Business Context
Why this change matters to merchants, customers, or platform governance; cite `INTENT.md` and owner decisions.

## 3. Requirements
Bullet list of approved requirements and acceptance criteria (including non-goals / explicit exclusions).

## 4. Proposed Changes
Concrete list of files created, modified, retired, or left untouched (grouped by logical commit/batch).

## 5. Affected Modules
Modules, adapters, workflows, CI pipelines, or documentation areas affected.

## 6. Architectural Implications
Impact on module boundaries, dependency direction, tenancy, contracts, and long-term maintainability; cite relevant ADRs.

## 7. Risks
Identified risks (security, tenancy, regression, operational, governance) and concrete mitigations.

## 8. Research References
Primary official sources consulted (URLs, versions, licenses, Adopt/Reject/Defer links). Never cite sources not actually inspected.

## 9. Test Strategy
Verification layers applicable to this change (unit, integration, arch, security, validator, negative fixtures, CI).

## 10. Implementation Evidence
Separate claims explicitly:
- **Implemented:** ...
- **Tests written:** ...
- **Tests executed:** ...
- **Tests passed:** ...
- **Tests failed:** ...
- **Not tested:** ...
- **Independently reviewed:** ...
- **UI changes:** `Yes` / `No`
- **Deployed:** `No` / details

## 11. Open Questions
Any unresolved business or architectural questions requiring Reviewer or Topu input.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** specific sign-off items.
- **Topu (Product Owner):** specific sign-off items.
