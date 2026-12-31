# Handoff
2026-12-31: R5 and R6 built on r5/channels (2087f03), full suites green, one final
review, not merged or deployed, no real accounts. See R5_R6_REPORT.md and
../../CURRENT_STATE.md.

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

Dashboard UI/UX overhaul done locally 2026-12-25 (tab shell + overview
cards + shared primitives; build/validator/eval OK; dashboard-check
mobile+desktop 8 tabs overflow 0, screenshots read). Parent: artisan
tests on VPS/CI, deploy staging+prod, Topu phone check. Pre-existing
uncommitted: platform/.env.example, platform/config/ai.php (Gemini model),
.verify-token.local, tools/prod-cutover.sh, tools/visual-check/prod-check.mjs.

2026-12-25 Messenger memory + order capture node (not deployed): history
in AiProvider (Gemini multi-turn, never re-ask), OrderExtractor +
deterministic extraction, OrderCaptureService validates/authorizes,
shared OrderService, migration 000010 customer fields, Orders UI shows
customer details, MessengerOrderCaptureTest 7 tests written. php
unavailable locally — parent runs artisan suite on VPS/CI, migrates,
deploys, retests real Page conversation (product+name+phone+address
across messages must create one order with COD total).

2026-12-25 Modern UI node (not deployed): reviewer spec in
docs/project/UI_DESIGN.md, all screens restyled (sidebar 248/topbar/KPI/
auth split/products+orders table-cards/inbox 3-panel/mobile bottom nav 5
+More sheet), API unchanged, tests 106/106, build OK, visual overflow 0
mobile+desktop screenshots read. Parent: deploy, Topu phone check.

2026-12-25 Backend context engineering node (not deployed): migration
000011 (handling_mode/context_slots/pending_action, ai_waive_limit),
ConversationState + SalesConversationService before AI reply
(Messenger+widget), structured intent extraction, negotiate bounded by
threshold/ai_waive_limit, cancel only after explicit confirm, modify
with server recalc, handoff AI pause + inbox PATCH handling toggle,
STATE JSON in Gemini prompt. Tests 116/116. Parent: migrate/deploy
staging, real Page retest. Note: parallel Inbox.vue expects
GET /inbox/conversations q/channel filters — backend does not implement
them yet (active_order + handling_mode are implemented).

2026-12-25 cancelled-order resurrection fix Implemented+Tested: DeterministicOrderExtractor current_order_intent; SalesConversationService capture_allowed + _order_collecting + post-cancel slot boundary/fresh extraction; OrderCaptureService rejects non-order/confirm and capture_allowed=false; cancel paths clear slots. Tests 132/132 (993 assertions). Parent: deploy staging/prod, real Page retest cancel -> Discount ache? (no new order) and explicit re-order with fresh details.

2026-12-25 product import UX Implemented+Tested: GET
/products/import-template (auth, sample CSV), flexible CSV columns
name,price required + description,availability,stock_count optional,
migration 000012 products.description, import sheet with steps/preview/
help/file picker/result/error list + downloadable error report.
Tests 134/134 (1013 assertions), build/validator/eval OK, import-check
mobile+desktop overflow 0. Parent: migrate/deploy, phone check.

Order-linked inbox: deploy migrations 000013+000014 (backfill) with code; verify prod conversation shows linked cancelled/confirmed orders.

2026-12-25 mode state machine Implemented+Tested: _mode
BROWSING|ORDERING|CONFIRMING|HANDOFF, UI payload priority, browsing
clears pending, slot prompt only ORDERING (invariant test), golden
transcripts in ConversationStateMachineTest. Tests 151/151. Parent:
deploy, real Page retest.

2026-12-26 Hi slot-prompt repair Implemented+Tested (not deployed):
greeting/smalltalk intent = browsing, combined greeting+order still
orders; ORDERING 30-min stale expiry to BROWSING keeping slots;
ordinal snapshot reconstructed from last assistant numbered list when
missing. Tests 157/157 on VPS scratch. Parent: deploy, retest live
Hi and Order for 4th on the Page conversation.

2026-12-26 bare-ordinal repair Implemented+Tested (not deployed):
"4th"/"4"/"the 4th" after list = product details + order/quantity
ask (was catalog search "No matches"); quantity-pending guard makes
the next bare number the quantity. Out-of-range/no-list/cancel-
pending guarded. Tests 164/164. Parent: deploy, retest live 4th.

2026-12-26 cloud VM push-access verification (demo commit per Topu request; docs-only, no code/runtime changes, production untouched).

2026-12-26 (Asia/Dhaka) M0 Engineering OS First implemented on branch `m0/engineering-os` (branched from `main` at `711f55e`; preservation tag `archive/pre-rebuild-v1` pushed to `origin` and verified via `git archive`). Authoritative state moved to root `CURRENT_STATE.md` (`PROJECT_STATE.md` retired per ADR 0005); root `INTENT.md`, `REVIEW_PACKET.md` (with full 29-item M0 checklist), upgraded `AGENTS.md`, 3-stage workflow, risk matrix, 12-layer quality strategy, 5 upgraded core skills, primary-source Laravel 13 + Nuno Maduro research, `SALVAGE_INVENTORY.md`, upgraded `validate.py` + `test_validator.py` (6/6 pass incl. 5 malformed fixtures), `engineering-os.yml`, fixed `ci.yml` Vite-before-test ordering, and env-based `tools/prod-cutover.sh`. Fresh zero-context subagent comprehension check passed and audit findings resolved. UI changes: No. Deployed: No. Next: verify green CI on `m0/engineering-os`, then submit `REVIEW_PACKET.md` to Reviewer and Topu for M0 sign-off before M1. See `CURRENT_STATE.md` (authoritative).

2026-12-26 (Asia/Dhaka) M0 Reviewer R1–R4 fixes applied on `m0/engineering-os` on top of CI-verified `11df40a` (both CI workflows succeeded: `51943079823` & `51943079814`): R1 (`4a7fc47`) reframed Laravel 13 / `laravel/ai` / tooling as M0 research recommendations subject to M1/M2 validation (not M2 commitments); R2 (`efa71fc`) hardened `tools/prod-cutover.sh` with `--dry-run` default, explicit `--execute` + `CONFIRM_PROD_CUTOVER=YES` + interactive TTY confirmation, strict env allowlist validation, zero unsafe heredoc/`sed` interpolation, and CI dry-run/validation checks; R3/R4 (this commit) clarified prior CI-verified HEAD (`11df40a`) vs R1–R2 (`efa71fc`) vs current HEAD, updated CI status to succeeded, recorded locked M1 guardrails (M1 NOT yet authorized), and explicitly separated implementer-spawned fresh zero-context subagent check (PASSED) from genuinely independent external agent check (Conditional/Pending). UI changes: No. Deployed: No. See `CURRENT_STATE.md` & `REVIEW_PACKET.md`.

2026-12-26 (Asia/Dhaka) M0 #28 final sync on `m0/engineering-os`: Reviewer approved R1–R4 and Criteria #1–#27; updated `CURRENT_STATE.md` and `REVIEW_PACKET.md` to record green CI on `ac3217e` (`engineering-os` `51945833599`, `ci` `51945833586`) and removed stale pending-CI wording. UI changes: No. Deployed: No. M1 NOT authorized. Awaiting Reviewer #28 confirmation and Topu #29 sign-off before merge to `main`.

2026-12-26 (Asia/Dhaka) M0 COMPLETED & APPROVED (#1–#28 Reviewer APPROVED; #29 Topu sign-off): merged `m0/engineering-os` (`0879004`, CI PASS `51948080659` & `51948080639`) into `main` via `abed743`; `archive/pre-rebuild-v1` tag (`711f55e`) and full Git history preserved. UI changes: No. Deployed: No. No pull to `test-sales`/`sales`. M1 NOT authorized yet — awaiting explicit Topu authorization. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Phase A (Design & Plan Only) authored on branch `m1/phase-a-design` from `main` (`d5c4ba0`): locked Policy Baseline P01–P08 in `BUSINESS_RULES.md` and `INTENT.md`, created `docs/architecture/M1_PHASE_A_DESIGN.md` (domain model, 7 module boundaries, 4 state machines, Phase B plan, risks, open decisions D1–D3, M1 acceptance criteria), and prepared M1 Phase A `REVIEW_PACKET.md`. No Phase B broad implementation, no app code, no UI changes, no deploy. Awaiting Reviewer Phase A review and Topu approval of D1–D3 before M1 Phase B. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Phase A revised on `m1/phase-a-design` per Reviewer `APPROVE WITH CHANGES` (`1599598` CI PASS `52054574401` & `52054574384`): locked D1 (merchant site/DB merchant-owned, secure API exact data, external authoritative, no website=>our DB, no anonymization engine M1, order cancel only), D2 (Owner full tenant, Admin delegated, Staff assigned tenant/multi-shop/shop scope, full RBAC deferred), D3 (inbox handoff indicator + unanswered count + takeover status + timeout/apology status only, no notification center); added explicit invalid-transition rejection guards, pre-send AI recheck + concurrency/idempotency locks, tenant/scope isolation, webhook safeguards, all 7 mandatory safeguards, updated `RISKS.md`, and added testable B1–B5 exit criteria. Phase B NOT authorized yet. UI changes: No. Deployed: No. See `CURRENT_STATE.md` & `REVIEW_PACKET.md`.

2026-12-27 (Asia/Dhaka) M1 Phase A APPROVED (`f9b38e1`, CI PASS `52059406574` & `52059406644`) & Phase B AUTHORIZED (start B1, tests before B2). Authored M1 Phase B1 on `m1/phase-b-design` (from `f9b38e1`): created `docs/decisions/0006-tenancy-hierarchy-and-scoped-access.md` (25-table MySQL 8.x composite `(id, tenant_id)` FK matrix, fail-closed `TenantContext`/`ShopContext`, unambiguous D2/P08 `Role x Scope x Action` matrix, `TenantAwareJob` `finally` context-reset contract, negative test cases `NT-01`–`NT-08`), updated `docs/decisions/README.md`, synced `docs/product/TENANCY_AND_ROLES.md`, and updated `CURRENT_STATE.md` & `REVIEW_PACKET.md`. B2 paused until B1 tests/CI + Reviewer check pass. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Phase B1 APPROVED (`d0890f2`, CI PASS `52061657522` & `52061657528`) & B2 AUTHORIZED. Authored M1 Phase B2 on `m1/phase-b-design`: marked `ADR 0006` Accepted, created `docs/decisions/0007-conversation-handoff-and-ai-safeguards.md` (shared 3-channel conversation core, allowlist transitions under `lockForUpdate`, `HUMAN` blocks AI, pre-send recheck race abort, P03 timeout no auto-AI & single idempotent apology, D3 minimal inbox, tenant-scoped audit events, `CH-01`–`CH-10`), and updated `docs/decisions/README.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`. B3 paused until B2 tests/CI + Reviewer approval. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Phase B2 APPROVED (`4feabae`, CI PASS `52062333767` & `52062333721`) & B3 AUTHORIZED. Authored M1 Phase B3 on `m1/phase-b-design`: marked `ADR 0007` Accepted, created `docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md` (no promise without merchant `ShopPolicy`, ambiguous refund->handoff, AI no payment verify, server-bound tenant/auth tool allowlist, fail-closed unknown + post-output guard, versioned auditable policy, `PA-01`–`PA-10`), and updated `docs/decisions/README.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`. B4 paused until B3 tests/CI + Reviewer approval. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Phase B3 APPROVED (`dc3edbf`, CI PASS `52063565573` & `52063565638`) & B4 AUTHORIZED. Authored M1 Phase B4 on `m1/phase-b-design`: marked `ADR 0008` Accepted, created `docs/decisions/0009-orders-identity-payments-and-external-sync.md` (`P05` normalized phone primary + conversation ID + non-blocking duplicate warning, `P04` payment proof vs Owner/Admin verify, `P07` cancel-only zero DELETE, `D1`/`P06` external authoritative vs internal DB with HMAC-verified idempotent stale-protected webhooks, `OS-01`–`OS-10`), and updated `docs/decisions/README.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`. B5 paused until B4 tests/CI + Reviewer approval. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Phase B4 APPROVED (`a3da069`, CI PASS `52064528974` & `52064529026`) & B5 AUTHORIZED. Authored M1 Phase B5 & M1 Exit Package on `m1/phase-b-design` (keeping B1–B4 intact): marked `ADR 0009` Accepted, created `docs/architecture/CRITICAL_FLOWS.md` (Website/Messenger/WhatsApp thin adapter contracts -> shared sales core, end-to-end sequences, M1 `laravel/ai` & Inertia v2 evaluation) and `docs/engineering/GOLDEN_TEST_SPECS.md` (`CI-01`–`CI-08`, 7-safeguard traceability across 46 specs, 164 v1 + 6 Python eval salvage map), and updated `docs/decisions/README.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`. Awaiting Reviewer B5/M1 approval & Topu M1 sign-off before M2. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M1 Flow C fix on `m1/phase-b-design` (after `f32c8c0` CI PASS `52065449246` & `52065449263`): clarified `docs/architecture/CRITICAL_FLOWS.md` Flow C so `source_version` is strictly authoritative whenever available, `occurred_at` applies ONLY when no version exists, and timestamp skew never rejects a higher version; synced `CURRENT_STATE.md` & `REVIEW_PACKET.md`. Awaiting Reviewer final M1 approval & Topu sign-off (no M2 yet). UI changes: No. Deployed: No.

2026-12-27 (Asia/Dhaka) M1 PR #1 merged to `main` (`c5cfc0a`) & M2 authorized (Node 2.1 only). Branched `m2/node-2-1-inventory` from `main` (`c5cfc0a`), audited `platform/` (Laravel `^13.17`, PHP `^8.3`, 43 app files, 17 migrations/11 custom tables, 8 JS/Vue + 9 Blade, 27 PHPUnit files/164 tests, SQLite-only test CI), and authored `docs/project/M2_IMPLEMENTATION_INVENTORY.md` mapping M1 ADRs `0006–0009` + flows + 46 golden specs vs existing code, P0–P2 gaps/risks, and M2.2–M2.10 gates. Zero logic/arch/app/UI/prod changes. Node 2.2 paused until Reviewer approves 2.1. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.1 APPROVED (`b724f40`, CI PASS `52070392871` & `52070392839`) & M2.2 AUTHORIZED. Branched `m2/node-2-2-schema` from `b724f40`: authored 7 modular migrations (`platform/database/migrations/m2/`) for all 25 ADR `0006–0009` tables with MySQL 8.x composite `(id, tenant_id)` FKs, dedup uniques, P05 non-unique phone, P07 `ON DELETE RESTRICT`, and clean reverse rollbacks; 25 modular Eloquent models (`platform/app/Domain/*/Models/`) with encrypted/`$hidden` credentials and zero auth/business logic; `platform/phpunit.m2.xml` + `platform/tests/M2/DatabaseSchemaIsolationTest.php` proving `NT-08` on real MySQL 8.4; and `m2-mysql` CI job in `.github/workflows/ci.yml`. Node 2.3 paused until Reviewer approves 2.2. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.2 APPROVED (`d5eac82`, CI PASS `52071634118` & `52071634084`) & M2.3 AUTHORIZED. Branched `m2/node-2-3-auth-roles` from `d5eac82`: removed `User::currentMerchant()` `first()` fallback + added fail-closed `EnsureCurrentMerchant` middleware on v1 routes (updated v1 tests to explicit `actingAsMerchant` + fail-closed assertions); added immutable `TenantContext`/`ShopContext`/`ContextStore`, fail-closed `ResolveTenantContext`/`ResolveShopContext` (`401`/`403`/`404`, zero client tenant/shop trust), default-deny `RoleScopeAuthorizer`/`M2Policy` (D2 `Owner`/`Admin`/`Staff`×`tenant`/`multi_shop`/`shop`), `EnsureJobTenantContext` worker `finally` reset, 4 thin protected M2 controllers + `routes/m2.php`, and MySQL 8.4 `AuthRoleIsolationTest` (`NT-01`–`NT-07`, cross-shop IDOR `404`, `P07` `405`). Node 2.4 paused until Reviewer approves 2.3. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.3 APPROVED (`3c38477`, CI PASS `52077172199` & `52077172114`) & M2.4 AUTHORIZED. Branched `m2/node-2-4-merchant-integration` from `3c38477`: added `Domain/Catalog` contracts (`ProductSourceAdapter`, `ProductSourceResolver`), DTOs/enums/exceptions, and Flow C `StaleEventGuard` (`source_version` strictly authoritative; clock skew never rejects higher version; `occurred_at` only when unversioned); added `Infrastructure/Catalog` `CatalogPayloadNormalizer`, `InternalProductSourceAdapter` (no-website merchants use our DB, fail-closed on unknown), `HttpExternalProductSourceAdapter` (strict HTTPS, encrypted Bearer token, bounded retries, immediate 4xx/malformed fail-closed, zero-secret `audit_logs(sync.fetch_failed)`), and `ProductSourceAdapterResolver`; added `Application/Catalog` `CatalogSyncService` (D1 `409` internal/inactive sync reject, `422` external manual-overwrite reject, `stock_count = null` internal status) and `AuthoritativeCatalogQueryService` (zero-invention AI/Order seam, live refresh or fail-closed `503`); added thin `ProductSourceController` (masked credentials) + `routes/m2.php`, MySQL 8.4 `MerchantIntegrationTest`, and extended CI Pint gate. Node 2.5 paused until Reviewer approves 2.4. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.4 APPROVED (`29453c3`, CI PASS `52079078534` & `52079078567`) & M2.5 AUTHORIZED. Branched `m2/node-2-5-webhooks` from `29453c3`: added `config/webhooks.php`, constant-time `HmacSignatureVerifier` (SHA-256 + replay window), pre-parse HMAC middleware (`VerifyMetaWebhookSignature`, `VerifyMerchantWebhookSignature` -> `403` before JSON parse), `WebhookIngestionService` + `WebhookIngestionController` + CSRF-exempt `/m2/webhooks/{messenger,whatsapp,merchant/{productSource}}` (server-side tenant/shop routing ignoring/stripping forged payload tenant IDs, DB unique dedup `200`/`ignored_duplicate`, D1 internal `409`, echo/WA-status zero-AI handling), `TenantAwareJob` workers (`ProcessChannelWebhookJob`, `ProcessMerchantSyncWebhookJob`) with `EnsureJobTenantContext` (`finally` reset), `$tries=3`/`$timeout=30`/`$backoff`, sanitized `failed()` handlers, ordering protection, `InboundAutomationDispatcher` + `GuardedAutomationDispatcher` blocking `HUMAN`/`CLOSED` automated sending, and MySQL 8.4 `WebhookSignatureAndRoutingTest` + `WebhookWorkerIsolationTest`. Node 2.6 paused until Reviewer approves 2.5. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.5 APPROVED (`307a2d7`, CI PASS `52083106617` & `52083106625`) & M2.6 AUTHORIZED. Branched `m2/node-2-6-inbox` from `307a2d7`: added D3 minimal inbox backend (`HandlingMode`, `InboxStatus`, `DomainTransitionException`, `OutboundReplySender`, `SafeManualReplySender` 24h window guard, `InboxQueryService` scoped list/pagination/filters/detail+history/unanswered handoff count, `InboxActionService` authorized-member-only assignment, strict `OPEN`/`HUMAN`/`CLOSED` allowlist + `HandoffEpisode` lifecycle, `lockForUpdate` pre-send manual reply guard requiring `HUMAN` & non-`CLOSED` with `client_message_id` idempotency, thin `InboxController` enforcing `Role×Shop` `ManageInbox` on every route), minimal functional D3 UI (`resources/views/m2/inbox.blade.php`, `resources/js/components/M2Inbox.vue`, mounted in `resources/js/app.js` with zero v1 overhaul), and MySQL 8.4 `MinimalInboxTest`. Node 2.7 paused until Reviewer approves 2.6. UI changes: Minimal functional M2 inbox view only (no design overhaul). Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.6 APPROVED (`e3852fb`, CI PASS `52084872304` & `52084872346`) & M2.7 AUTHORIZED. Branched `m2/node-2-7-ai-handoff` from `e3852fb`: completed primary-source `laravel/ai v1.7.0` B5 spike (verdict: DO NOT adopt in M2.7 due to singleton worker BYOK key retention in `AiManager::$onDemandProviders`/`$instances` and `config/ai.php` collision with v1; implemented stateless thin `HttpGeminiAiGateway` + deterministic `FakeAiGateway` behind `AiGatewayContract`); added Domain `Ai` DTOs/guards (`AiCredentials` redacted debug, `AiToolAllowlistValidator`, `PostOutputPolicyGuard`), Application `TenantContextAssembler` (D1 authoritative catalog + shop-isolated policy), `AiToolExecutor` (P04 payment submission only + `ai.tool_denied`), `SalesConversationOrchestrator` (`P01`/`P02`, fail-closed catalog/AI outage handoff, `lockForUpdate` pre-send recheck aborting in-flight HUMAN/close races), `P03` `HandoffTimeoutService` + `ProcessHandoffTimeoutJob` (`EnsureJobTenantContext`, single idempotent apology, zero `HUMAN -> AI` auto-reopen), monotonic `ShopPolicy.policy_version` + `policy.updated` audit in `ShopAccessController::updatePolicy`, and MySQL 8.4 `AiOrchestrationSafetyTest` + `HandoffAndPreSendRecheckTest`. Node 2.8 paused until Reviewer approves 2.7. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.7 APPROVED (`d53026b`, CI PASS `52087066008` & `52087066093`, SDK rejected) & M2.8 AUTHORIZED. Branched `m2/node-2-8-orders-payments` from `d53026b`: added Domain `Orders` (`OrderStatus`, `PaymentStatus`, `OrderDomainException`, `PhoneNormalizer` BD/E.164 `P05`, `OrderPricingCalculator` exact `bcmath` pricing/delivery/free-threshold/COD snapshots ignoring client/AI prices/discounts); added Application `OrderService` (D1 authoritative revalidation via `AuthoritativeCatalogQueryService` failing closed `503` on external outage, idempotent key dedup, `P05` non-blocking `duplicate_phone_warning`, `P04` confirm guard, `P07` cancel-only clearing active `conversation_slots` + writing `_post_cancel_boundary`), `PaymentService` (`P04` proof submission `SUBMITTED` only, Owner/Admin locked `bcmath` verification/rejection), and `OrderQueryService`; added thin `Role×Shop` `OrderController` (`VerifyPayment` Owner/Admin-only, Staff `403`, `DELETE` `405`), unified `AiToolExecutor` payment proof through `PaymentService`, and authored MySQL 8.4 `OrderAndPaymentLifecycleTest` (`OS-01`–`OS-05`, `OS-10`). Node 2.9 paused until Reviewer approves 2.8. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.8 APPROVED (`dd7ed50`, CI PASS `52088452943` & `52088452967`) & M2.9 AUTHORIZED. Branched `m2/node-2-9-release-gate` from `dd7ed50`: added `platform/tests/M2/ReleaseGateArchitectureAndParityTest.php` (programmatic middleware audit across all `m2/*` routes, Domain boundary purity audit, `CI-01` 3-channel Website/Messenger/WhatsApp parity, full E2E webhook->AI->HUMAN->Order->Payment->Cancel pipeline); patched `nesbot/carbon` (`3.16.1 -> 3.17.0`, `composer audit` clean 0 advisories); ran secret scan across 487 tracked files + full Git history + `laravel.log` (0 hits), `php -l`, Pint, Vite `npm run build`, 25-table MySQL 8.4 migrate/rollback/remigrate, full `38/38` MySQL 8.4 suite, v1 `164/164`, and authored `docs/project/M2_RELEASE_GATE_REPORT.md` (security matrix, 46-spec mapping, release checklist, known issues). Node 2.10 & deploy paused until Reviewer approves 2.9. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.

2026-12-27 (Asia/Dhaka) M2.9 APPROVED (`7e38a61`, CI PASS `52091009617` & `52091009959`) & M2.10 AUTHORIZED. Branched `m2/node-2-10-release-readiness` from `7e38a61`: authored `docs/project/M2_RELEASE_READINESS.md` (complete M1->M2 traceability matrix across ADRs `0006–0009` + `P01–P08` + `D1–D3`, live external API staging verification plan with zero exposed credentials, v1 coexist/cutover/rollback procedures, Topu local UI review gate, Redis/prod config verification, `PASS`/`BLOCKED` readiness checklist, and Topu owner decisions) and `docs/operations/M2_DEPLOYMENT_AND_ROLLBACK_RUNBOOK.md` (backup, hardened `.env`, Redis/DB 0-1 split, 25-table migration, `systemd` queue worker & `P03` scheduler supervision, smoke tests, instant rollback); synced secret-free M2 keys into `platform/.env.example` and added automated prod/Redis/env config safety test to `ReleaseGateArchitectureAndParityTest.php` (`39/39` M2 MySQL 8.4 tests). Zero production deploy, zero auto-cutover. Awaiting Reviewer M2.10 approval & Topu milestone M2 sign-off. UI changes: No. Deployed: No. See `CURRENT_STATE.md`.
2026-12-28: Opus from-scratch review of `88ef574` written to `docs/reviews/V2_ARCHITECTURE_REVIEW.md` (docs only). Tests executed and passed: M2 39/39 on MySQL 8.4 and MariaDB 10.11, v1 164/164, validator. 17 behaviour probes reproduced defects those suites miss. Not tested: live Gemini/Meta/WhatsApp, browser UI. Next: Reviewer verdict, then R0. Topu confirmed all decisions Q1-Q8 (report section (e)); R0 must amend P02, P04, INTENT 3 and ADRs 0007-0009. Deployed: No.

2026-12-28: Reviewer approved the v2 review with conditions and authorized R0 only. R0 written (docs only): ADR 0010, ADR 0011, amendments to INTENT, P02, P04 and ADR 0007-0009, corrected M2 PASS claims (12 of 46 specs do not hold, 12 are service level only), 117 acceptance criteria for R1-R8, new gate rule. Tests for the criteria: none yet. Next: Reviewer approves R0, then R1. Deployed: No.

2026-12-28: Reviewer approved R0 (after the ADR 0011 correction: an unclear send is never repeated automatically) and authorized R1. R1 built on `r1/foundation` in three batches (`7c01932`, `f48c0c5`, `5f0eaef`). Executed and passed: v2 288/288 on MySQL 8.4 and MariaDB 10.11, v1 166/166. 13 of 14 criteria pass, AC-R1-05 partly. Branch naming rule added to CONTRIBUTING.md. Not tested: live Gemini/Meta/WhatsApp/SMTP. Not independently reviewed. Next: Reviewer approves R1, then R2. Deployed: No.

2026-12-28: Reviewer approved R1 with conditions (AC-R3-06 and AC-R4-10 are release blockers, AC-R1-05 outstanding) and authorized R2. `v2` fast-forwarded to `8f27ccd`. R2 plan and criteria AC-R2-33 to 35 written on `r2/messenger-delivery`. Next: build R2. Deployed: No.

2026-12-29: R2 built on `r2/messenger-delivery` in three batches (`00679aa`, `d53e5c8`, `8ce8960`). Executed and passed: v2 526/526 on MySQL 8.4 and MariaDB 10.11, v1 166/166. All 35 criteria have passing tests; AC-R2-11 and AC-R2-35 depend on a choice of the Reviewer. Not tested: real Meta/Gemini/WhatsApp/SMTP. Not independently reviewed. `bfb4453` (without B3) installed on `test-sales` for Topu's test; a later commit needs a new database there. Topu: the UI is redesigned fully in R8 (AC-R8-05, 06). Next: Reviewer approves R2, then R3. Deployed: No.

2026-12-29: Reviewer approved R2 with conditions and authorized R3 in isolation. Applied in `74821a6`: nothing automatic, also no notice or apology, leaves while automatic replies are off. AC-R2-11 and 35 reworded, AC-R2-36 (guided Meta login, App Review, life of a token) added as a blocker for the first real merchant. Passed: v2 527/527 on both databases, v1 166/166. Next: Reviewer confirms R2 and the merge to `v2`; R3 on `r3/ai-catalog`. Deployed: No.

## 2026-12-29: R3, B1 to B3 built, paused by Topu
- Branch `r3/ai-catalog`: B1 `23d9970`, B2 `4c2ae40`, B3 `53ce054`. Nothing merged, nothing deployed. `test-sales` stays at `bfb4453`.
- **Not done:** B4 (real model), R3 report, R3 review. No real Gemini, Meta or WhatsApp was used.
- **Waiting for others:** the Reviewer on merging R2 (`e9f5e0d`) into `v2`; Topu on the fixed customer texts and on keeping audit logs for 90 days.
- **Continue here:** `docs/project/R3_PLAN.md`: "to be confirmed" under B3, then B4. Migrations changed, so a v2 database made earlier must be made new.

## 2026-12-29: R2 merged into v2, R3/B4 run
- `v2` fast-forwarded to `e9f5e0d`. `main` untouched.
- B4 run at Topu's instruction: [R3_B4_RESULTS.md](R3_B4_RESULTS.md). The Reviewer's authorization is asked for.
- Next: Reviewer's answer, then the R3 report. Nothing deployed.

- Run 3 of B4 is recorded in R3_B4_RESULTS.md; the Reviewer's verdict is awaited. Nothing merged.

## R4 built, waiting for review (2026-12-30)

Branch `r4/chat-orders`, code `731d79b`. Evidence, open points and choices to confirm: [R4_REPORT.md](R4_REPORT.md). Next: Reviewer verdict, then a real-page test on `test-sales`. No merge or production without authorization.

## 2026-12-30: R4 conditionally approved, conditions open
- Reviewer: conditional approval of `731d79b`. Conditions: real-model ordering validation (no real orders, outputs recorded), independent review of the seven fixes, the owner's ten choices.
- Topu accepted the choices. Website chats: the customer must confirm before a total counts as seen (not in `731d79b`).
- Second review: three of the seven fixes partial; fixed in `c4801ae`, not reviewed again.
- Ordering run 1 (`gemini-3.5-flash-lite`): 15 of 27 judged, 12 expected, 3 not; 12 stopped by the provider's limit. [evidence/R4_ordering_run1.jsonl](evidence/R4_ordering_run1.jsonl). Complete it later.
- Stale documents updated. INTENT.md not edited (needs the owner's approval).
- Nothing merged, nothing deployed, no real page. AC-R2-36 open.
