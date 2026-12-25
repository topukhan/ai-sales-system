---
name: security-audit
description: Audit code and staging for security issues before deploy. Use before production cutover and after auth/widget/order changes.
---
# Security Audit
- Tenant isolation: cross-tenant read/update/delete denied on every endpoint.
- Auth: session regeneration, logout invalidation, CSRF, throttle.
- Widget: origin exact-match, no secrets in embed, rate limits, idempotency.
- Injection: prompt injection cannot change price/stock/order authority.
- Secrets: none in repo, audit logs, or public responses. Headers on staging.
- Dependencies: composer/npm audit; fix or record accepted risk.
- Report findings by severity with evidence; fix P0 before deploy.
