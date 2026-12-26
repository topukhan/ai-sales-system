# Agent Workflow — Three-Stage Engineering Review Pipeline

Every meaningful engineering task follows this three-stage pipeline, proportional to risk and complexity (do not create heavy ceremony for a trivial typo fix).

## Stage 1 — Research and Design
Before writing code:
1. Clarify the business outcome against [INTENT.md](../../INTENT.md) and [BUSINESS_RULES.md](../product/BUSINESS_RULES.md).
2. Read [CURRENT_STATE.md](../../CURRENT_STATE.md) and relevant ADRs in [docs/decisions/](../decisions/README.md).
3. Inspect existing code and salvage references directly (never guess).
4. Research official primary documentation and ecosystem solutions before designing custom infrastructure (Research-first gate).
5. Identify affected modules, business invariants, tenant isolation risks, and security boundaries.
6. Compare at least two alternatives and recommend the simplest design that meets requirements. Record significant decisions as an ADR (ADR gate).

## Stage 2 — Plan and Review
Before implementation, prepare a clear plan covering:
- Files to create and modify (module ownership)
- Contracts, adapters, and dependency direction
- Database migrations / schema impact (if any)
- API and frontend contract changes (if any)
- Queue, webhook, and idempotency implications
- Security, authorization, and tenant-isolation checks
- Tests and verification commands
- Recovery / rollback strategy and required approvals

**Review rules:**
- Significant plans go to **Reviewer** (Architecture Authority) via [REVIEW_PACKET.md](../../REVIEW_PACKET.md) before implementation.
- Business decisions and high-risk/irreversible changes require **Topu's** explicit approval.
- Small, reversible low-risk tasks may proceed autonomously with proportionate self-check.

## Stage 3 — Implementation and Diff Review
Implement **only** the approved scope (Scope gate). After implementation:
1. Inspect the full `git diff` — remove unrelated edits or scope creep.
2. Verify architectural boundaries, file/method size targets, security, and tenant isolation.
3. Run all applicable checks: Engineering OS validator, unit/feature/arch tests, formatter (Pint), static analysis (Larastan/PHPStan), and frontend typecheck/lint/tests where applicable.
4. Update affected documentation, [CURRENT_STATE.md](../../CURRENT_STATE.md), [REVIEW_PACKET.md](../../REVIEW_PACKET.md), and [docs/project/HANDOFF.md](../project/HANDOFF.md).
5. Report factual evidence separating `Implemented`, `Tests written`, `Tests executed`, `Tests passed`, `Tests failed`, `Not tested`, `Independently reviewed`, `Not independently reviewed`, `UI changes`, and `Deployed`.
6. Submit significant changes to **Reviewer** for independent diff review; the implementer must never self-approve high-risk work.

## File Batch Limit & Multi-Agent Coordination
- **Batch size:** Target **3–5 files** per reviewable commit/batch. When a cohesive change requires more files, explain why, split into logical commits, and keep each batch independently understandable.
- **Multi-model interchangeability:** Any fresh agent or model must be able to resume strictly from repository files (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, ADRs) without chat history.
- **Parallel editing:** Never allow multiple agents to edit the same files concurrently without explicit branch or ownership separation.
- **Six mandatory gates:** Research-first, ADR, Evidence, Scope, Preservation, and Business-authority.
