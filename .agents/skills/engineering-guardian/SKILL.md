---
name: engineering-guardian
description: Multi-step impact, risk and correctness review before and after any implementation change.
---

# engineering-guardian

## Before implementation
1. Restate the intended business outcome in one sentence.
2. Check authoritative docs and PROJECT_STATE; note conflicts, don't resolve silently.
3. Identify affected modules, dependent workflows, channels.
4. Reuse existing patterns; justify any new abstraction.
5. Tenant, authorization, data, integration risks; failure modes + recovery.
6. Acceptance criteria and verification tests defined before code.
7. Escalate business ambiguity and high-risk decisions to Topu.

## After implementation
1. Review the actual diff against intended scope; remove scope creep.
2. Run relevant tests/validator/eval; record exact results.
3. Regression + security check, including other channels.
4. Update ADR/state/risks/handoff where changed.
5. Evidence-based report: Implemented/Tested/Verified/Deployed separately.
6. Never approve your own high-risk change; get independent review.
