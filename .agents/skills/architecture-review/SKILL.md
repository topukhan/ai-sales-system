---
name: architecture-review
description: Review module boundaries, dependency direction, contracts/adapters, data ownership, tenancy isolation, and alternatives before structural changes; produce ADRs.
---

# Architecture Review

Use this skill before introducing new modules, schema designs, external integrations, AI/queue pipelines, or structural dependencies.

## Locked Baseline Constraints
Verify every proposal against `INTENT.md` and `docs/decisions/`:
- Modular monolith (no microservices).
- Hierarchy: `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Messenger, WhatsApp share one sales domain).
- Explicit server-side tenant context (no hidden global magic; tenant-safe queues and webhooks).
- Separated domains: Catalog != Inventory != Product Sources != Orders; Customer Identity != Channel Identity != Ad Attribution.
- Provider-neutral AI layer and explicit conversation state machine with typed slots.
- Ecosystem-first (reuse vetted Laravel 13 packages before hand-rolling).

## Review Protocol
1. **Map module boundaries & ownership:** Identify which module owns each table, entity, event, and invariant. Reject shared mutable ownership across modules.
2. **Verify dependency direction:** Confirm `Controllers -> Application -> Domain <- Infrastructure`. Domain must never import HTTP requests, channel SDKs, or AI transport clients.
3. **Evaluate contracts & adapters:** Introduce interfaces/contracts only where genuine replaceability, boundary isolation, or test seams exist (avoid ceremonial 1-to-1 interfaces).
4. **Check tenancy & security boundaries:** Trace tenant/shop context from HTTP/webhook entry -> DB queries -> composite FKs -> Policies -> queued Jobs -> outbound calls.
5. **Assess coupling & maintainability:** Flag giant services (>300 lines), fat controllers, untyped JSON blobs, synchronous external I/O inside webhooks, or duplicated channel orchestration.
6. **Compare alternatives:** Evaluate at least two viable options (cost, complexity, risk, reversibility, Laravel ecosystem fit). Recommend the **simplest architecture** that satisfies actual requirements without speculative infrastructure.
7. **Record ADR & review packet:** Write an ADR in `docs/decisions/` (using `docs/templates/ADR_TEMPLATE.md`) and populate `REVIEW_PACKET.md` for independent Reviewer sign-off before implementation.
