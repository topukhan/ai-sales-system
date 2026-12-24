---
name: architecture-review
description: Review boundaries, coupling, alternatives and tenancy before structural change; record ADR.
---

# architecture-review

1. Draw current boundaries: domain, adapters, providers, UI, connectors.
2. Check coupling: contracts only; no channel logic in domain, no domain rules in adapters.
3. Tenant isolation: every query/job/message carries tenant context; test cross-tenant denial.
4. Compare at least two alternatives with cost/risk; prefer simplest that meets requirements.
5. Record decision as ADR in docs/decisions/ with consequences and revisit trigger.
