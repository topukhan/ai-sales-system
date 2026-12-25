# ADR 0004 — Tenant isolation
Shared MySQL schema; tenant-owned rows carry tenant_id + FK + index;
composite FKs where cross-tenant relations possible. Tenant context resolved
server-side from authenticated merchant membership or trusted channel mapping;
client-supplied tenant_id never trusted. Policies on every protected resource;
global query scope as defense-in-depth, not sole control. Jobs carry explicit
validated tenant context. Failure: deny without leaking existence.
Denial tests: unauthenticated, cross-tenant read/update/delete, identifier
tampering, nested resources, job context. MySQL supported: 8.x (verify on VPS
before deploy; SQLite tests do not prove MySQL). Python prototype is reference
only, not part of Laravel deployment.
