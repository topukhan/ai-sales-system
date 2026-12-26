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

Availability design 2026-12-25 (Topu decision, docs only): two source types normalized to one model — count-based site-DB sync + status-based manual in/low/out for Messenger/semi-online; AI never invents availability, order creation revalidates, full inventory non-goal. docs/architecture/AVAILABILITY.md; implemented same day (below).

Decision-free advance 2026-12-25: LoadAbuseTest, SecurityHeaders middleware, staging-smoke script, queue design doc, M1_RC_CHECKLIST (all remaining gates BLOCKED-OWNER). Tests unverified locally (no php), parent VPS verify expected 66/66.

## Next recommended action
Topu decisions (cutover window, SMTP, Gemini key, Meta test assets, order policy, backup retention); then production cutover per docs/operations/PRODUCTION_CUTOVER.md and/or Messenger adapter per docs/architecture/MESSENGER_ADAPTER.md. (CI green incl MySQL 8.4 migrate, run 51733967943, maintained via repo deploy key.)

Pricing/COD design 2026-12-25 (Topu + reviewer agreed, docs only):
merchant-configured delivery zones (not hardcoded), charges, free
threshold, COD on/off+fee, partial advance (bKash/Nagad) + remaining COD;
separate order amount fields, pricing service authoritative, snapshot at
confirmation, never recalculate confirmed order, AI communicates only,
quote invalidated on change. docs/architecture/PRICING_AND_COD.md;
implemented same day (below).

Availability + pricing/COD implemented 2026-12-25 (decisions resolved):
migration 000007 (product availability_status/source/stock_count/is_active/
availability_updated_at; merchant delivery_charge/free_delivery_threshold/
cod_enabled/cod_fee; delivery_zones tenant FK cascade; order subtotal/
discount/delivery_charge/cod_fee/grand_total/advance_paid/due_amount/
delivery_zone_name/payment_method, total=grand_total, existing orders
backfilled from total). Product API validates + normalizes (count derives
status 0 out / <=5 low / else in, status source clears count); dashboard
row availability select (count read-only) + active toggle. PricingController
GET/PUT /pricing + zones CRUD tenant-scoped (cross-tenant 404), Pricing.vue
dashboard section. proposeOrder takes optional delivery_zone_id +
payment_method (cod/prepaid), rejects inactive/out-of-stock/count<qty 422,
server-computes subtotal/delivery (zone else default, free at threshold)/
cod_fee (cod+enabled only, cod while disabled 422)/grand/due, forged
amounts ignored, snapshot on order; Orders.vue breakdown. FakeProvider
states out/low stock, never a count, inactive not offered; Gemini prompt
carries availability_status/is_active, never invent. AvailabilityPricingTest
8 tests; full suite 74/74 (530 assertions) run locally with php, npm build
OK, validator OK, run_fake + eval 6/6 OK, visual-check local mobile 390 +
desktop overflow 0, screenshots read. Not pushed/deployed by this node;
production untouched. Gaps: partial advance collection/confirmation,
quote invalidation, count sync contract, stale-availability handoff,
Gemini live untested.

Messenger adapter Implemented+Tested locally 2026-12-25 (not deployed, no
real secrets): GET/POST /api/messenger/webhook (env verify token handshake,
X-Hub-Signature-256 raw-body HMAC env app secret, 403 invalid/missing, rate
limit 300/min), messenger_pages page_id->tenant mapping (dashboard page_id +
active only, secrets env MESSENGER_*), PSID conversation mapping on shared
domain (channel fields, PSID hidden, closed->fresh), mid dedup unique
tenant+channel+mid, echo/receipt ignore, AI reply via shared provider +
Graph MessengerClient (faked in tests, delivery pending/sent/failed, retry
on duplicate delivery), inbox manual reply sends + 24h guard. Tests 82/82
(579 assertions), npm build OK, validator OK, visual-check overflow 0.
Gaps: Meta app review/advanced access + Live mode + webhook subscription,
per-page encrypted tokens (v1 one env token), queue/backoff, postbacks/
attachments/outside-24h tags, Messenger order capture node, real Graph
untested. docs/architecture/MESSENGER_ADAPTER.md.

Multi-merchant secrets refactor 2026-12-25 (Topu correction: merchants never
touch env): ENV keeps platform secrets only (Meta app secret, verify token,
SMTP, platform Gemini fallback, APP_KEY). Per-merchant secrets in DB
encrypted (Laravel Crypt): messenger_pages.page_access_token per page +
merchants.gemini_api_key BYOK overriding platform. Dashboard write-only
masked inputs, status only (has_token/has_key), rotate/remove, never
returned/serialized/logged. Messenger send decrypts page token, env token
only as first-page migration fallback; AI resolves merchant key first.
Migration 000009. MerchantSecretsTest 4 tests (encryption at rest, never
returned, cross-tenant, rotate/remove, Graph token + env fallback, BYOK
override + fallback). npm build + validator + run_fake + eval 6/6 OK.
php unavailable in agent env (apt lock held by system process) so artisan
tests + visual-check unverified here — parent verifies on VPS/CI before
deploy. Not pushed/deployed. docs/architecture/SECRETS_AND_TENANCY.md.

2026-12-25 Messenger token validation node Implemented+Tested locally
(91/91, 634 assertions; build/validator/run_fake/eval 6/6 OK; visual-check
mobile+desktop overflow 0, screenshot read; not pushed/deployed): page
token saved only after Graph GET /me?fields=id confirms the
token belongs to the entered page_id (store + rotate + page_id change with
kept token). Mismatch/invalid/unavailable -> 422 with clear message, nothing
saved, old token kept on failed rotate; dashboard shows the exact server
reason. Fixes green "Token saved" for a wrong Page ID. Parent: publish,
staging+prod deploy, merchant re-enters correct Page ID + token.

2026-12-25 Messenger debug_token validation Implemented+Tested locally
(98/98, 664 assertions; validator/run_fake/eval 6/6 OK; not deployed):
when MESSENGER_APP_ID + MESSENGER_APP_SECRET env are set, page token is
validated via Graph debug_token (is_valid, type PAGE, profile_id ==
page_id, app_id == ours, pages_messaging scope) with distinct 422
messages (not_page/wrong_app/missing_scope); otherwise GET /me?fields=id
fallback. Safe logs only. Parent: deploy + set app id/secret env.

2026-12-25 Messenger live-status + App Review readiness: token validation
via Graph debug_token (app ID/secret env configured on staging+production);
production merchant Page connected/active with encrypted token + merchant
Gemini key, AI provider Gemini; Meta webhook verified and Meta test webhook
POST returned 200 in production. Real customer message still blocked because
app is unpublished (only admin/developer/tester messages delivered) — needs
App Review Advanced Access + Live mode, then non-role retest. Legal pages
Implemented locally (/privacy, /terms, /data-deletion; public Blade, no
invented company) + docs/project/APP_REVIEW.md (pages_messaging and
conditional pages_manage_metadata justifications, checklist, screencast
script, reviewer instructions). Not deployed/pushed by this node; legal URLs
go live only after deploy.

2026-12-25 Dashboard UI/UX overhaul Implemented locally (not deployed):
tab shell (Overview/Products/Inbox/Orders/Widgets/Messenger/Pricing/Settings,
hash deep-link, one section at a time), desktop sidebar + mobile header/tab
grid (no horizontal scroll), overview status cards (products/conversations+
unread/orders+pending/Messenger/widget/AI key from existing endpoints) +
setup checklist, shared btn/input/card/badge/empty/alert primitives in
app.css, all sections restyled, Inbox labels/badges/message bubbles.
npm build OK, validator/run_fake/eval 6/6 OK, dashboard-check.mjs mobile
390 + desktop all 8 tabs overflow 0, screenshots read (mock-data harness;
no php locally so artisan tests unverified here — parent VPS/CI).

2026-12-25 Messenger conversation memory + order capture Implemented
locally (not deployed; php unavailable in agent env, artisan tests
unverified here — parent VPS/CI): AiProvider reply takes recent history
(20 turns); Gemini sends multi-turn contents + never-re-ask system rule,
Fake resolves follow-ups from history; widget also passes history.
OrderExtractor contract (AI proposes structured fields only) +
DeterministicOrderExtractor (Bangla/Banglish/English labelled fields,
BD phone normalize, latest product mention) + OrderCaptureService
(backend validates name/phone/address/product, asks only missing fields
in customer's language, out-of-stock refusal, fingerprint idempotency,
cancelled re-order allowed) + shared OrderService extracted from widget
proposeOrder (price authority/availability/pricing-COD snapshot, one path
all channels). Migration 000010 orders customer_name/phone/address;
Orders UI shows them. MessengerOrderCaptureTest 7 tests (Bangla
multi-turn + duplicate + Meta retry, English qty/COD fee, Banglish
missing-field, out-of-stock, invalid phone, history follow-up, Gemini
history/extraction contract). npm build + validator + run_fake + eval
6/6 OK. Parent: run suite, migrate, deploy staging+prod, real Page
multi-turn retest.

2026-12-25 Modern UI per ChatGPT reviewer spec Implemented locally (not
deployed): docs/project/UI_DESIGN.md; Inter + indigo #4F46E5 + neutral
canvas, 248px sidebar, topbar, page headers, Overview KPI cards (real data
only) + setup progress, auth split brand panel, Products/Orders desktop
table + mobile cards, Inbox 3-panel desktop / list-detail mobile with back,
Widgets/Messenger/Pricing/Settings consistent cards, mobile bottom nav 5
(Overview/Products/Inbox/Orders/More sheet). Functionality/API unchanged.
Verified: artisan 106/106 (734 assertions), npm build OK, validator/
run_fake/eval 6/6 OK, modern-check.mjs mobile 390 + desktop login/register
+ all 8 tabs overflow 0, screenshots read. Parent: deploy staging+prod,
Topu phone check.

2026-12-25 Backend context engineering Implemented+Tested locally (not
deployed): migration 000011 conversations handling_mode(ai/human),
context_slots, pending_action + merchants ai_waive_limit (pricing API +
Pricing.vue field, 0=never waive). ConversationState builder (DB
authoritative active order latest pending/confirmed, known slots,
pricing policy, handling mode, pending action) passed to AiProvider
reply; Gemini system prompt carries STATE JSON + rules. Structured
intent extraction (Deterministic+Gemini): intent_type
order/negotiate/cancel/modify/handoff/confirm/question,
conditional_cancel, modify fields, requested discount, yes/no response.
SalesConversationService before AI reply on Messenger+widget:
post-confirmation negotiate free delivery/discount within threshold or
ai_waive_limit applies server-side (totals snapshot + audit + system
message, idempotent), else polite decline with reason + keep-or-cancel
(conditional cancel never cancels without explicit confirm);
cancel asks explicit confirmation via pending_action, confirm moves
pending/confirmed->cancelled in this path only; modify
address/phone/qty updates order with server recalc; handoff sets
human+waiting_merchant, AI paused (ack once, then persist-only),
merchant toggles back via PATCH /inbox/conversations/{id}/handling;
known slots merged into extraction, never re-asked. Inbox payloads
carry active_order. MessengerContextTest 10 golden tests; full suite
116/116 (842 assertions), npm build, validator/run_fake/eval OK.
Parent: migrate + deploy staging, real Page retest (negotiate/cancel/
modify/handoff), Topu check.

Cancelled-order resurrection fix 2026-12-25: capture gate requires explicit current-turn order/confirm intent or an in-progress collection; question/negotiate/cancel/modify/handoff never capture from remembered slots. Customer- and merchant-cancel clear context order slots and set a message boundary; explicit re-order after cancel uses only fresh post-boundary slots (legacy cancelled conversations repaired on next turn). Regression tests: Discount ache?/dam koto? after cancel creates no order, explicit re-order needs fresh slots, question mid-collection does not capture then slot turn continues. Full suite 132/132 (993 assertions). Not deployed/pushed by this node.

Product import UX 2026-12-25 Implemented+Tested locally (not deployed):
downloadable CSV template with sample rows; import sheet explains
Download -> Replace rows (keep first row) -> Upload, example preview,
required name,price and optional description,availability,stock_count.
Backend accepts optional columns in any order and old name,price files;
description column added (migration 000012, editable in product sheet,
included in Gemini catalog); stock_count derives availability and wins
over availability; invalid optional values rejected per row with values
for the UI error list + downloadable product-import-errors.csv. Full
suite 134/134 (1013 assertions), npm build, validator/run_fake/eval OK,
import-check + compact-check mobile 390px/desktop overflow 0, screenshots
read. Parent: migrate + deploy staging/prod, Topu phone check.

Order-linked inbox 2026-12-25: messages.order_id+metadata structured events, backfill, inline order cards, linked orders panel/bar/sheet, timeline, status actions. Tests 139/139, build OK, inbox visual overflow 0. Not deployed by this node.

Conversation mode state machine 2026-12-25 Implemented+Tested (not
deployed): explicit mode BROWSING|ORDERING|CONFIRMING|HANDOFF in
context_slots._mode (legacy derived), exposed in ConversationState.
UI payload (Messenger quick_reply/postback catalog:*) outranks text/AI
extraction. Browsing intent (catalog/bestseller/budget/search, short
search turns while catalog on screen e.g. "Pain relif", "Spray type
kichu nai") clears pending_action, keeps order slots for resume.
INVARIANT: OrderCaptureService slot prompt/capture only in ORDERING.
Golden transcripts: catalog->bestseller->search->spray after order
history (no slot prompt), UI payload priority, browsing clears pending
cancel, order->browse->resume, handoff. Full suite 151/151 (1195
assertions) on VPS copy, validator/run_fake/eval OK. Parent: deploy
staging/prod, real Page retest Bestseller/Pain relif/Spray.

Hi/smalltalk + stale ORDERING + ordinal snapshot repair 2026-12-26
Implemented+Tested (not deployed): pure greeting/smalltalk (Hi, salam,
kemon acho, thanks, bye) is browsing — deterministic reply, no slot
prompt, pending lapses, slots kept; greeting + explicit ordering in
one turn still orders. ORDERING idle 30+ min (_mode_at, legacy falls
back to previous message time) expires to BROWSING on the next
message, slots kept, bare slot answer places nothing (paused reply),
explicit order resumes/completes. Missing shown-list snapshot is
reconstructed from the last assistant numbered list (tenant products
only) before ordinal resolution. Golden: Hi mid-ordering, Hi+order,
stale expiry, ordinal old list. Full suite 157/157 (1319 assertions)
on VPS scratch copy, validator/run_fake/eval 6/6 OK. Parent: deploy
staging/prod, real Page retest Hi / Order for 4th.

Bare-ordinal selection repair 2026-12-26
Implemented+Tested (not deployed): bare "4th"/"4"/"the 4th"/"fourth"
after a shown list selects that product (snapshot only), replies
details + "order? how many?", sets _pending_question=quantity; next
bare number/"2 ta" is the quantity answer (ORDERING, slot ask for
missing only), details instead of quantity orders quantity 1.
Guards: quantity-pending/mid-ORDERING bare number = quantity, never
reselection; out-of-range/no-list = choose-from-list clarification,
never search "No matches"; cancel-pending bare number re-asks
confirm (no select/cancel); 31+ menu 1/2/3 = menu choices. Golden:
screenshot Bestseller->4th->2->details order x2, variants, out of
range/no list, quantity guards, mid-ordering quantity, cancel
pending. Full suite 164/164 (1430 assertions), validator/run_fake/
eval 6/6 OK. Parent: deploy staging/prod, real Page retest 4th.
