# Security Audit — 2026-12-25 (guidance mode, Cloudflare security-audit skill)
Scope: platform/ Laravel app. Focused review, not full 6-phase. Threat model:
unauthenticated visitor, malicious merchant member, cross-tenant attacker,
prompt-injection customer. Production untouched.

## Fixed (P1)
1. CORS: Laravel default config allowed api/* from any origin and WidgetCors
   reflected any Origin. WidgetCors now reflects only origins the
   widget allows (+ X-Visitor-Token in Allow-Headers). Test: SecurityAuditTest.
2. Gemini API key was in URL query (log/history leak). Now x-goog-api-key
   header. AI-failure audit stored raw provider error (could embed key/URL);
   now error class only. Test included.
3. Visitor could message a closed conversation and reopen it via AI reply
   status overwrite, defeating merchant close. Now 422, status unchanged.
4. ProductPolicy authorized any merchant the user belongs to, unlike
   Conversation/Order policies (current-merchant context). Aligned; a member
   of A+B cannot reach B products while context is A. Test included.
5. Order idempotency race: concurrent duplicate propose could 500 on unique
   constraint; now returns existing order. Confirm + merchant status
   transitions now lockForUpdate inside transaction (check-then-act race).
6. Product price unbounded; capped. Inbox detail loaded unbounded messages;
   capped latest 200.

## Checked, no finding
Cross-tenant: products/widgets/inbox/orders tenant-scoped + policies, 404 no
leak. Visitor token Str::random(48), SHA-256 at rest, hash_equals, hidden
from inbox serialization. Origin normalization exact-match. Rate limits
per IP+widget, auth throttle. CSRF on merchant routes, widget API token-auth
(no cookies). Prompt injection: FakeProvider catalog-only; order price
server-side only. Secrets: none in repo (scan clean), .env not tracked.
Audit logs: no tokens/secrets after fix 2.

## P2 fixed 2026-12-25 (same day, P2 hardening node)
- Visitor token expiry: visitor_token_expires_at, 30-day TTL
  (VISITOR_TOKEN_TTL_DAYS), legacy rows backfilled created_at+30d, expired
  denied 404 same as wrong token. Test: P2HardeningTest.
- Register enumeration: unique rule removed; existing email (case-insensitive)
  gets a generic response, no account/merchant created, no session, timing
  padded with a hash; registration race on unique index returns same generic.
- Per-widget global rate cap (all IPs) added beside per-IP cap:
  bootstrap 600, conversations 100, messages 300, fetch 1200 per minute,
  env-tunable. Test: third distinct IP blocked, other widget unaffected.
- Verification this node: php not available in the agent environment, so
  artisan tests + visual-check could NOT run — Implemented, tests written
  but unverified locally; CI/staging must confirm. npm build OK, validator
  OK, run_fake OK, golden eval 6/6.

## Accepted / remaining (P2)
- Gemini provider untested live; prompt-injection test is FakeProvider path.
- Dependency audit: composer audit clean (no advisories). npm audit blocked
  by registry policy in this environment (403 policy_denied) — rerun in CI.
- Verification: tests 45/45 (268 assertions), npm build OK, validator OK
  (33 docs, 8 skills), run_fake OK, golden eval 6/6, visual-check mobile+
  desktop overflow 0 (screenshots read).

## Pinned skills
security-audit SKILL.md sha256 aaa50f472a339eb6ee810d9f7e6fb695f93c0c33bb426b816e2de62dc1445165
web-design-guidelines SKILL.md sha256 360b1240acfffa95e76373db9f837a1f28aba8f6d4c361e3d588be0eaefaa070
Sources/dates in docs/engineering/SKILL_GOVERNANCE.md.
