# Project State
Last updated: 2026-12-25 (Asia/Dhaka)

## Current milestone
M1 — Laravel platform scaffold + website vertical slice.

## Active work
M1 scaffold + merchant auth/tenancy + website widget slice + reliability node + merchant inbox Implemented+Tested in platform/ (Laravel 13.49.0, Vue 3, Widget public_id + origin check, tenant-bound Conversation/Message, idempotent client_message_id, FakeProvider catalog-grounded replies, Gemini behind env, embed public/widget.js, audit log). Reliability: per-minute rate limits keyed IP+widget public_id (bootstrap 60, conversations 10, messages 30; login 10 IP+email, register 5 IP; env-tunable in config/rate_limits.php, 429 JSON), origin normalization exact-match (scheme/port/subdomain/userinfo/path confusion rejected), abuse + prompt-injection + audit-secret tests. Inbox: tenant-scoped list (latest message, unread via last_read_message_id, status filter, pagination), detail, mark read, manual reply role=merchant (closed rejected), status transitions open/waiting_customer/waiting_merchant/closed, assignment to own members only, audit events, Vue polling inbox UI; cross-tenant detail/actions 404 no leak, visitor_token_hash hidden. Widget reply-fetch: cursor polling endpoint (visitor-token header auth, restricted schema, no-store, rate limit 120/min), widget.js polls + renders merchant replies, responsive. Order flow: tenant-bound Order/OrderItem, server catalog price authority (client/AI price never read), explicit customer confirmation, idempotent per tenant+conversation+key, pending/confirmed/cancelled transitions, merchant orders UI. Widget setup UI + product edit (name/is_active, tenant-scoped CRUD, disabled 403, install snippet no secret). Security audit node 2026-12-25 (Cloudflare skill guidance mode): CORS origin reflection + Laravel default CORS closed, Gemini key header-only, AI-failure audit sanitized, closed-conversation visitor message rejected, ProductPolicy current-merchant aligned, order idempotency/transition races locked. Report docs/project/SECURITY_AUDIT_2026-12-25.md. Tests 45/45 (268 assertions), npm build OK, validator OK, visual-check mobile+desktop overflow 0. P2 hardening same day: visitor token 30-day expiry, per-widget global rate caps, register generic response (P2HardeningTest written; php unavailable in agent env so artisan tests unverified locally — CI must confirm; npm build/validator/run_fake/eval OK). Password reset node same day: Laravel broker (hashed token, 60-min expiry), generic forgot response (no enumeration), rate limits forgot 5/min IP+email + reset 10/min IP, reset kills all sessions + rotates remember_token, forgot/reset Vue UI (labels/autocomplete/focus-visible, mobile-first), PasswordResetTest 4 tests written; php unavailable locally so tests + visual-check unverified here — parent verifies on VPS/CI. npm build + validator OK. Not Deployed by this node; production untouched. Mail driver log until SMTP configured (owner decision). Production readiness docs same day: docs/operations/PRODUCTION_CUTOVER.md (backup/separate Laravel prod/nginx switch/rollback/checklist/owner decisions) + docs/architecture/MESSENGER_ADAPTER.md (design only, no code). Catalog completeness same day: product search (?q=, tenant-scoped, LIKE-escaped, limit 500), CSV import POST /products/import (header name,price; max 512KB/500 rows; valid rows import, every bad row reported by line; duplicates in file or existing catalog rejected case-insensitively, never merged; audit catalog.imported), delete of ordered product returns 409 with message (UI shows it; delete UI/endpoint already existed), dashboard search + import upload UI with per-row error list (labels/focus-visible/aria-live, mobile-first). CatalogTest 4 tests written; php unavailable locally so artisan tests + visual-check unverified here — parent verifies on VPS/CI (expected 56/56). npm build + validator + run_fake + eval 6/6 OK.

## Completed work
- Read-only reconnaissance + independent challenge (2026-12-25).
- Owner decisions: history preservation not required; production unchanged
  by default during M0; prototype = baseline; MIT holder Tofayel Ahmed Topu;
  commits only as Topu, no co-author.
- Prototype baseline verified: run_fake OK, golden eval 6/6 (2026-12-25).

## Pending work
- Published to GitHub main (4b8c480) except .github/workflows file (app lacks workflows permission; add manually). M1 decisions made: Laravel 13 + Vue, MySQL, switchable filesystem disk, website slice, own Meta assets, production sales.topukhan.pro.bd with backup/rollback.
- Product architecture/stack milestone after M0. Messenger/WhatsApp/tenancy
  are not implemented.

## Blockers
None for M0. Product build blocked on post-M0 architecture decisions.

## Known risks
History split local vs GitHub; single-tenant prototype; production demo
running on manual deploy; auth/session weaknesses in prototype. See RISKS.md.

## Last verified commit
Prototype baseline 8759a75 (local master) before M0 commits.

## Repository state
Local master + GitHub main snapshot; owner allows clean restart.

## Runtime state
Demo live at sales.topukhan.pro.bd (VPS systemd+nginx). Untouched by M0.

Availability design 2026-12-25 (Topu decision, docs only): two source types normalized to one model — count-based site-DB sync + status-based manual in/low/out for Messenger/semi-online; AI never invents availability, order creation revalidates, full inventory non-goal. docs/architecture/AVAILABILITY.md; implementation pending.

Decision-free advance 2026-12-25: LoadAbuseTest, SecurityHeaders middleware, staging-smoke script, queue design doc, M1_RC_CHECKLIST (all remaining gates BLOCKED-OWNER). Tests unverified locally (no php), parent VPS verify expected 66/66.

## Next recommended action
Topu decisions (cutover window, SMTP, Gemini key, Meta test assets, order policy, backup retention); then production cutover per docs/operations/PRODUCTION_CUTOVER.md and/or Messenger adapter per docs/architecture/MESSENGER_ADAPTER.md. (CI green incl MySQL 8.4 migrate, run 51733967943, maintained via repo deploy key.)
