# Handoff
2026-12-25: M1 reliability node Implemented+Tested in platform/ (on top of
scaffold + auth/tenancy + website widget slice).
Rate limiting (config/rate_limits.php, env-tunable, per minute): widget
bootstrap 60, conversations 10, messages 30 — keyed IP + widget public_id,
so one widget exhausted does not block another merchant's widget from same
IP; login 10 keyed IP+email, register 5 keyed IP. 429 JSON on widget API.
Origin hardening: Widget::normalizeOrigin canonicalizes scheme://host[:port]
(lowercase host, default port dropped); path/query/fragment/userinfo/
non-http(s)/malformed rejected; exact match only. Widget creation validates
+ stores normalized origins, deduped.
Abuse tests (WidgetAbuseTest, 8): message limit 429 creates no message/AI
call/audit; bootstrap+conversation limits; per-widget isolation; auth
throttle; origin confusion (subdomain/scheme/port/path/userinfo/malformed)
denied, case/default-port allowed; creation normalization; prompt injection
cannot invent discount/price or leak other merchant catalog (FakeProvider);
audit log contains no visitor token/hash.
Tests 23/23 (123 assertions); npm build OK; validator OK; run_fake OK;
eval 6/6. CI green incl MySQL 8.4 migrate (51733967943) via deploy key.
Not deployed, production untouched, not pushed (parent publishes).
Gaps: no order flow yet; Gemini provider untested live; rate limit
store is cache-backed (database cache in prod config — verify under load
before cutover); no per-conversation limit. Next: order flow.
See PROJECT_STATE.md (authoritative).

2026-12-25 inbox node Implemented+Tested: InboxController tenant-scoped
list/detail/read/reply/status/assign + ConversationPolicy (current-merchant
context), migration assigned_user_id + last_read_message_id, manual reply
role=merchant distinct from visitor/assistant, closed reply rejected,
invalid transitions 422, assignment own-members-only, audit
conversation.manual_reply/status_changed/assigned, Vue Inbox.vue polling
10s in dashboard (list/detail/reply/status/assign, error+notice, form reset).
Cross-tenant every endpoint 404. Tests 30/30 (168 assertions), build OK.
Not deployed, production untouched, not pushed (parent publishes).

2026-12-25 widget reply-fetch + order flow Implemented+Tested (38/38, 225
assertions; build OK; validator OK; visual-check overflow 0 mobile+desktop,
screenshots read). Fetch: GET api/widget/{id}/conversations/{c}/messages
?after_id=, X-Visitor-Token header, restricted schema, no-store, 120/min.
Orders: propose/confirm public endpoints, catalog price authority, forged
price ignored, idempotent, customer confirmation required before merchant
confirm, cross-tenant invisible. Gaps: no stock/availability, no payment,
no delivery info collection, Gemini untested live. Parent: publish, staging
deploy + migrate, CI check.

2026-12-25 widget setup UI + catalog completeness Implemented+Tested
(41/41, 252 assertions; build OK; validator OK; visual-check overflow 0
mobile+desktop, screenshots read). Widgets: name + is_active migration,
tenant-scoped CRUD (cross-tenant 404), disabled widget public 403, origin
validation/normalization, dashboard Widgets section (create/list/copy
install snippet data-public-id only, no secret, enable/disable/delete with
confirm, labels/focus/aria-live/empty/loading/error). Product edit inline
UI (endpoint existed, policy-checked) + labels/states. Parent: publish,
staging deploy + migrate (000005), CI.

2026-12-25 security audit node: guidance-mode focused review per Cloudflare
security-audit skill. Fixed P1s: CORS reflection + Laravel default CORS,
Gemini key in URL, AI-failure audit secret leak, closed-conversation visitor
message/reopen, ProductPolicy tenant-context inconsistency, order race
500/transition check-then-act, unbounded price/inbox messages. Report:
docs/project/SECURITY_AUDIT_2026-12-25.md. Tests 45/45, build/validator/
visual-check overflow 0, composer audit clean, npm audit registry-blocked.
Not pushed/deployed by this node; production untouched.

2026-12-25 P2 hardening Implemented (tests written, NOT run locally — php
missing in agent environment; parent/CI must verify): visitor token expiry
migration 000006 + config/security.php TTL 30d, expired 404; per-widget
global rate caps beside per-IP (600/100/300/1200 per min env-tunable);
register existing-email generic response + AuthForm notice. npm build OK,
validator OK, run_fake OK, eval 6/6. Visual-check not run (needs php serve).
Parent: publish, CI, staging deploy + migrate 000006. Production untouched.

2026-12-25 password reset node Implemented (tests written, unverified
locally — no php in agent env; parent verifies on VPS, last 48/48):
PasswordResetController forgot (generic, no enumeration, timing pad) +
reset via Laravel broker (hashed token, 60-min expiry, single-use),
invalid/expired/unknown same message, sessions deleted + remember_token
rotated on reset, rate limits auth-forgot 5/min IP+email, auth-reset
10/min IP, notification mail (log driver default; SMTP = owner decision),
AuthForm forgot/reset modes + labels/autocomplete/focus-visible.
PasswordResetTest 4 tests. npm build OK, validator OK. Not pushed/deployed,
production untouched.

2026-12-25 production readiness docs node (docs only, no code, production
untouched, not pushed): docs/operations/PRODUCTION_CUTOVER.md — exact
Python demo -> Laravel cutover plan (timestamped backup incl runtime
data/.env/nginx/systemd + checksums, separate Laravel production
dir/DB/php-fpm pool/env beside demo, pre-switch health checks, nginx-only
switch with .bak rollback, verification checklist, rollback triggers,
owner decisions: cutover window, SMTP, Gemini key, Meta assets, order
policy COD/delivery, backup retention, Python data fate).
docs/architecture/MESSENGER_ADAPTER.md — design only: page_id trusted
tenant resolution, hub verify + X-Hub-Signature-256 raw-body HMAC,
mid-based dedup, PSID conversation mapping, 24h window policy,
failure/token handling, security build gate. No Messenger code until
Topu provides own Meta test assets + approves node.

2026-12-25 catalog completeness node: product search (?q= tenant-scoped,
LIKE-escaped), CSV import POST /products/import (header name,price, 512KB/
500-row caps, per-row error report, duplicate names in file/existing catalog
rejected case-insensitively, audit catalog.imported), ordered-product delete
409 + UI message, dashboard search/import UI mobile-first. CatalogTest 4
tests (search isolation, import errors/duplicates, bad header/non-csv,
delete policy + 409). php unavailable locally: tests + visual-check
unverified here, parent verifies VPS/CI (expected 56/56). npm build,
validator, run_fake, eval 6/6 OK. Not pushed/deployed, production untouched.

2026-12-25 independent retest node (reviewer gate, different agent than
fixer): P1-1 CORS, P1-3 closed reopen, P1-4 policy context already had
SecurityAuditTest coverage, code re-read confirmed. New
IndependentRetestTest (5 tests): P1-2 Gemini key header-only via Http::fake
+ audit no-leak existing; P1-6 price cap 100000000 + inbox detail latest-200
cap/order; AI outage (message persisted 202, manual reply during outage,
duplicate order propose = 1 order, retry = exactly 1 AI reply); /up health.
P1-5 idempotency duplicate already OrderFlowTest. Observability:
docs/operations/OBSERVABILITY.md (logging stack/single, daily available,
failed_jobs table, /up; alert route + retention = owner decision).
php unavailable locally: new tests unverified here, parent VPS/CI verify
(expected 61/61). npm build + validator run this node.

2026-12-25 decision-free advance node: LoadAbuseTest (5 tests: duplicate
message/order burst collapse to 1, rate limit trips + writes nothing,
polling volume cursor no dup/skip, security headers), SecurityHeaders
middleware (nosniff, Referrer-Policy same-origin, X-Frame-Options DENY,
frame-ancestors none, Permissions-Policy; widget script embed unaffected),
tools/staging-smoke/smoke.sh (no secrets; run live: pages/widget/up OK,
headers FAIL until this node deploys — expected), queue design
docs/architecture/QUEUE_AND_ASYNC_AI.md (not implemented: worker operation
is owner/cutover decision), docs/project/M1_RC_CHECKLIST.md (gates mapped
PASS vs BLOCKED-OWNER). php unavailable locally: tests unverified here,
parent VPS verify (expected 66/66). npm build, validator, run_fake,
eval 6/6 OK. Not pushed/deployed, production untouched.

2026-12-25 availability design (docs only, no code): Topu decision —
availability has two source types normalized to one internal model:
count-based synced from merchant site DB, status-based manual
(in_stock/low_stock/out_of_stock) for Messenger/semi-online sellers.
AI must know availability, never invents it; order creation revalidates;
full inventory management remains non-goal. docs/architecture/
AVAILABILITY.md + BUSINESS_RULES + M1_RC_CHECKLIST updated (stock gate
resolved as design, implementation pending). Not pushed/deployed,
production untouched.

2026-12-25 pricing/COD design (docs only, no code): Topu + reviewer
agreed — delivery zones/charges/free threshold/COD on-off+fee/partial
advance (bKash/Nagad, remainder COD) are merchant-configured, never
hardcoded or AI-invented. One pricing service authoritative; order amount
fields separate (subtotal/discount/delivery_charge/cod_fee/grand_total/
advance_paid/due_amount/cod_collectible), snapshotted at customer
confirmation, confirmed orders never recalculated; quote invalidates on
item/zone/config change; AI communicates only.
docs/architecture/PRICING_AND_COD.md + BUSINESS_RULES + M1_RC_CHECKLIST
updated (order policy gate resolved as design, implementation pending).
Not pushed/deployed, production untouched.

2026-12-25 availability + pricing/COD Implemented+Tested (74/74, 530
assertions, php run locally; build/validator/run_fake/eval OK; visual-check
local mobile+desktop overflow 0, screenshots read): migration 000007,
product availability normalization (count 0 out/<=5 low/else in, status
clears count), dashboard availability select + active toggle, merchant
pricing config + delivery zones CRUD (cross-tenant 404), proposeOrder
revalidates availability (inactive/out/count<qty 422) and snapshots
subtotal/discount/delivery/cod_fee/grand/advance/due/zone/payment
(total=grand_total, forged amounts ignored, free threshold boundary,
COD disabled 422), Orders breakdown UI, Fake/Gemini availability grounding
(never a count). Decisions resolved; RC checklist rows PASS. Gaps: advance
collection, quote invalidation, count sync, stale handoff, Gemini live.
Not pushed/deployed, production untouched. Parent: publish, staging
deploy + migrate 000007, CI.

2026-12-25 Messenger adapter node Implemented+Tested locally (82/82, 579
assertions; build/validator/visual-check overflow 0; not pushed/deployed,
production untouched, no real secrets): webhook verify + signature HMAC,
page_id tenant mapping + dashboard config (page_id only), mid dedup,
echo/receipt ignore, PSID shared-domain conversations, Graph client faked
in tests, manual inbox reply send + 24h guard. Parent: publish, staging
deploy + migrate 000008, set MESSENGER_* env on server from vault secrets,
subscribe Page webhook in Meta app, app review for real customers.

2026-12-25 multi-merchant secrets node Implemented locally (not
pushed/deployed): platform secrets env-only; per-merchant page token +
optional Gemini BYOK encrypted in DB (migration 000009), dashboard
write-only masked + status + rotate/remove, send/AI resolution merchant
first with env fallback. MerchantSecretsTest written (4 tests); php
unavailable locally so artisan + visual-check unverified — parent: run
tests, visual-check, publish, staging+prod deploy + migrate 000009, then
merchant pastes page token + Gemini key in dashboard (no env editing for
merchant secrets; env keeps app secret/verify/SMTP/platform key only).

2026-12-25 token validation: Graph-verified page token on save (91/91
local). Not pushed/deployed. Parent: publish + deploy staging/prod, then
merchant disconnects wrong Page ID and reconnects correct ID + token;
app secret env + AI_PROVIDER=gemini still pending for live replies.

2026-12-25 debug_token validation (98/98 local, not deployed): set
MESSENGER_APP_ID + MESSENGER_APP_SECRET in server env to enable proper
page-token validation; without them /me?fields=id fallback applies.

2026-12-25 App Review readiness node (not deployed/pushed): public legal
pages /privacy, /terms, /data-deletion in Laravel (guest-accessible, linked,
accurate to current disconnect/request-deletion capability) +
LegalPagesTest; docs/project/APP_REVIEW.md with permission justifications,
submission checklist, 2–3 min screencast script, reviewer instructions
(credentials to be added only in Meta at submission). Current Messenger
truth: debug_token validation, production Page connected, Gemini provider,
Meta test webhook 200; real message blocked by unpublished app role limits
until App Review/Live. Parent: deploy legal pages, verify logged-out URLs,
prepare reviewer account/test Page, submit review.
