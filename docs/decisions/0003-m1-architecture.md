# ADR 0003 — M1 architecture
Decision (Topu, 2026-12-25): Laravel 13 + Vue dashboard + embed JS widget,
modular monolith, MySQL shared schema, switchable filesystem disk (local ->
S3-compatible), website vertical slice first, own Meta test assets,
production sales.topukhan.pro.bd with backup/rollback before cutover.
Why: owner-maintainer stack, tenancy/auth/queue ecosystem, one deployable.
Rejected: Python product foundation, separate Node services, microservices,
DB-per-merchant. Revisit: after website slice verified in production.
