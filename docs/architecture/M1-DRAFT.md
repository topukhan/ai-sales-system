# M1 Architecture Draft (for Topu decision, 2026-12-25)

> **Historical (v1/M2).** A draft from before the build. Current: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md).

Status: DRAFT. No stack selected, no product code started.

## Recommendation (Muse reasoning)
Laravel (API + queue + policies) + Vue merchant dashboard + tiny embeddable
JS widget. Why: Topu's production stack, tenancy/auth/queue/scheduler built
in, one deployable monolith fits VPS + future hosted. Rejected: keep Python
prototype as product (auth/tenancy/dashboard would be hand-built), Node
separate services (more moving parts, no benefit yet), microservices (premature).

## Shape
Channel adapters (Website widget / Messenger webhook / WhatsApp webhook)
-> normalized message contract -> tenant resolver -> conversation domain
-> AI orchestration (provider plug, catalog-grounded) -> business validation
-> reply / order tool / human handoff. Catalog adapters normalize merchant
sources. All rows tenant-scoped; policies + cross-tenant denial tests.
Queue for webhooks/AI calls: idempotency keys, retry with backoff, dead-letter
record, durable unprocessed actions. Audit log for orders/config changes.

## Decisions for Topu
1. Stack: Laravel+Vue monolith (recommended) or alternative?
2. Database: MySQL (current hosting familiarity) vs PostgreSQL?
3. First build slice: tenancy+auth+dashboard skeleton, or channel-first?
4. Meta app/Page + WhatsApp number: own test assets first (recommended).
5. Hosting: current VPS first (recommended), hosted SaaS later.

## Reviewer refinements (ChatGPT, 2026-12-25)
Direction approved. Add: channel-specific trusted tenant resolution (never
client-supplied tenant_id), AI proposes / app authorizes, explicit
conversation lifecycle + message delivery states, defined idempotency
(external message id scope, duplicate webhook/order protection), provider
capability boundaries. First slice = thin vertical: one merchant -> website
widget -> conversation -> AI response, with auth/tenancy tests/audit.
DB rule: existing reliable MySQL -> MySQL 8.4 LTS, else evaluate PostgreSQL;
shared schema, no DB-per-merchant. Meta assets own test setup before Meta
integration, not blocking website slice. VPS-compatible staging, production
untouched. Before code: ADR + domain boundaries + DB ownership model +
vertical-slice acceptance criteria, Topu approval, then incremental build.

## Owner decisions (Topu, 2026-12-25)
Laravel latest (13.x; 13.49.0 on 2026-12-22) + Vue + embed widget, MySQL,
filesystem disk abstraction (local first, S3-compatible driver switchable
without code change) for catalog/media files, website vertical slice first,
own Meta test assets, deploy to production sales.topukhan.pro.bd (backup +
rollback of current Python demo before cutover).
