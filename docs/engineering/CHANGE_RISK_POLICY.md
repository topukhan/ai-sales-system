# Change Risk & Approval Matrix

Every task must be classified by risk level **before implementation** (Master Prompt §18).

| Risk Level | Examples | Required Process & Approvals |
|---|---|---|
| **Low** | Documentation updates, unit/feature tests, formatting (Pint/Prettier), small reversible refactors within one module | Primary agent may proceed autonomously. Run applicable checks and report factual evidence. |
| **Medium** | New modules, new dependencies, API or DTO contract changes, shared domain structures, non-destructive additive migrations, new skills | Documented Stage 1–2 design/plan + proportionate **Reviewer** check. Update ADR if structural. |
| **High** | Tenant isolation, authentication/authorization/RBAC, major schema redesign, credential/secret handling, order & payment invariants, webhook signature/idempotency, cross-module architecture | Mandatory `engineering-guardian` + `architecture-review`, full `REVIEW_PACKET.md`, **independent Reviewer approval**, and **Topu approval** where business impact exists. Implementer cannot self-approve. |
| **Critical / Irreversible** | Destructive data operations, irreversible migrations, production secrets/access, disconnecting external merchant accounts, risky production deployments, destructive remote Git operations (`reset --hard`, force-push, history rewrite) | **Explicit human approval from Topu required before execution.** Never assume approval from silence. Document backup + rollback plan first. |

## Mandatory Engineering Gates
1. **Research-first gate:** Inspect primary official docs before designing custom infrastructure.
2. **ADR gate:** Record significant architectural decisions, alternatives, and revisit triggers in `docs/decisions/`.
3. **Evidence gate:** Zero completion claims without executed verification evidence.
4. **Scope gate:** No unrelated file changes or silent scope expansion.
5. **Preservation gate:** Never delete or overwrite valuable assets without verified preservation and approval.
6. **Business-authority gate:** Never silently invent or alter business policies.
