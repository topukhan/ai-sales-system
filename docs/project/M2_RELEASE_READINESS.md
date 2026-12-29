# M2 Final Integration & Release Readiness (`M2_RELEASE_READINESS.md`)

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Milestone / Node:** `M2 — Technical Foundation`, **Node 2.10 (Final Integration & Release Readiness)**
- **Branch:** `m2/node-2-10-release-readiness` (built incrementally on Reviewer-approved Nodes `2.1`–`2.9`; `main` untouched at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`)
- **Correction 2026-12-28:** **NOT READY.** Several `PASS` marks do not hold. The corrected verdict for each spec is in [M2_RELEASE_GATE_REPORT.md](M2_RELEASE_GATE_REPORT.md) §0. M2.10 is not to be merged or deployed; work continues with nodes R0–R8.
- **Engineering Readiness Status (withdrawn, original claim):** PASS (all 9 technical nodes `2.1`–`2.9` Reviewer-approved; full MySQL 8.4 suite + v1 `164/164` + Vite build + Pint + `composer audit` `0` + secret scan `0`)
- **Production Release Status:** **BLOCKED — Awaiting M2.10 Reviewer Approval, Owner Decisions (Topu), Staging Live-API Verification & Topu Final UI Review.**
- **Production Safety:** **NO production deploy executed; NO auto-cutover; external `test-sales` and `sales` servers untouched.**

---

## 1. M1 -> M2 Complete Traceability Matrix (Policies `P01`–`P08`, Decisions `D1`–`D3`, ADRs `0006`–`0009`)

| Locked Authority | Requirement Summary | M2 Implementation (Code & Schema) | Approved Node | Deterministic Verification (Real MySQL 8.4) | Status |
|---|---|---|---|---|---|
| **`ADR 0006` / `D2` / `P08`** | Multi-tenant hierarchy (`TENANT -> SHOPS -> CHANNELS`), 25 tables w/ composite `(id, tenant_id)` FKs, fail-closed `TenantContext`/`ShopContext`, `Owner`/`Admin`/`Staff` (`tenant`/`multi_shop`/`shop`), `TenantAwareJob` `finally` clear | `database/migrations/m2/*` (7 migrations / 25 tables), `Domain/Tenancy/*`, `ResolveTenantContext`, `ResolveShopContext`, `EnsureJobTenantContext`, `EnsureCurrentMerchant` (v1 `first()` fallback removed) | M2.2 (`d5eac82`), M2.3 (`3c38477`) | `DatabaseSchemaIsolationTest` (`NT-08`), `AuthRoleIsolationTest` (`NT-01`–`NT-07`), `ReleaseGateArchitectureAndParityTest` (all `m2/*` route middleware audit) | **PASS** |
| **`ADR 0007` / `P02` / `P03` / `D3`** | Shared 3-channel conversation core; `HUMAN` blocks AI; `lockForUpdate` pre-send recheck aborts in-flight takeover/close; `P03` timeout sends <=1 idempotent apology & NEVER switches `HUMAN -> AI`; D3 minimal inbox only (no CRM/notification center) | `InboxQueryService`, `InboxActionService`, `SafeManualReplySender`, `InboxController`, `M2Inbox.vue`, `SalesConversationOrchestrator`, `HandoffTimeoutService`, `ProcessHandoffTimeoutJob` | M2.6 (`e3852fb`), M2.7 (`d53026b`) | `MinimalInboxTest` (`CH-06`–`CH-10`, `CI-06`), `HandoffAndPreSendRecheckTest` (`CH-02`–`CH-06`), `WebhookWorkerIsolationTest` | **DOES NOT HOLD** — timeout never started, no sending |
| **`ADR 0008` / `P01` / B5 Spike** | Provider-neutral `AiGatewayContract` (`laravel/ai v1.7.0` rejected in spike -> stateless `HttpGeminiAiGateway` + `FakeAiGateway`); no promise without versioned `ShopPolicy`; ambiguous refund -> `HUMAN`; server-bound tool allowlist; `PostOutputPolicyGuard` | `Domain/Ai/*`, `Infrastructure/Ai/*`, `TenantContextAssembler`, `AiToolExecutor`, `SalesConversationOrchestrator`, `ShopAccessController::updatePolicy` (`policy_version++` + audit) | M2.7 (`d53026b`) | `AiOrchestrationSafetyTest` (`PA-01`–`PA-10`), `ReleaseGateArchitectureAndParityTest` (Domain zero-SDK/zero-Infra purity) | **DOES NOT HOLD** — English-only guard, tools do nothing |
| **`ADR 0009` / `D1` / `P06`** | Merchant-owned external catalog authoritative (`external_api` blocks manual overwrite `422`); no-website merchants use our DB (`internal` blocks sync `409`); strict HTTPS + encrypted credentials; Flow C `StaleEventGuard` (`source_version` strictly authoritative, clock-skew safe) | `Domain/Catalog/*`, `Infrastructure/Catalog/*`, `CatalogSyncService`, `AuthoritativeCatalogQueryService`, `ProductSourceController` | M2.4 (`29453c3`) | `MerchantIntegrationTest` (`OS-06`, `OS-09`), `WebhookWorkerIsolationTest` | **PASS** |
| **`ADR 0009` / `CRITICAL_FLOWS` Webhooks** | Raw-body HMAC verify BEFORE JSON parse (`403`); replay window <=300s; server-side tenant routing (payload `tenant_id` ignored/stripped); DB unique dedup (`200 ignored_duplicate`, 0 jobs); async `TenantAwareJob` retries/timeouts/sanitized `failed()` | `config/webhooks.php`, `HmacSignatureVerifier`, `VerifyMetaWebhookSignature`, `VerifyMerchantWebhookSignature`, `WebhookIngestionService`, `ProcessChannelWebhookJob`, `ProcessMerchantSyncWebhookJob`, `WebhookIngestionController` | M2.5 (`307a2d7`) | `WebhookSignatureAndRoutingTest` (`CI-02`–`CI-04`, `CI-07`, `OS-07`, `OS-08`), `WebhookWorkerIsolationTest` | **PARTLY** — event lost if the queue fails |
| **`ADR 0009` / `P04` / `P05` / `P07`** | `bcmath` authoritative order snapshots + idempotency; `P05` normalized phone + non-blocking duplicate warning (no unverified auto-merge); `P04` payment claim != verified (`Staff` `403`, Owner/Admin locked verify); `P07` cancel-only + slot clearing + `405 DELETE` | `PhoneNormalizer`, `OrderPricingCalculator`, `OrderService`, `OrderCancellationService`, `PaymentService`, `OrderQueryService`, `OrderController`, unified `AiToolExecutor` | M2.8 (`dd7ed50`) | `OrderAndPaymentLifecycleTest` (`OS-01`–`OS-05`, `OS-10`), `ReleaseGateArchitectureAndParityTest` (`CI-01` 3-channel parity + E2E) | **PARTLY** — `OS-04`, `OS-05`, `CI-01` |
| **`SECURITY_BASELINE` / M2.9 Gate** | Zero secrets in repo/history/logs; zero dependency advisories; full MySQL 8.4 suite + 25-table rollback/remigrate; v1 `164/164` regression green; Vite build + Pint + Engineering OS validator | `docs/project/M2_RELEASE_GATE_REPORT.md`, `ReleaseGateArchitectureAndParityTest`, `composer.lock` (`nesbot/carbon 3.17.0`) | M2.9 (`7e38a61`) | Full MySQL 8.4 `phpunit.m2.xml`, v1 `phpunit.xml`, `composer audit`, secret scan, CI `m2-mysql` + `platform` + `validate` | **PASS** |

---

## 2. Resolution of M2.9 Release Conditions (Staging & Cutover Requirements)

### Condition 1 — Live External API Verification Plan (Zero Credentials Exposed)
All external APIs are deterministically verified via `Http::fake` in CI. Before enabling live traffic on staging (`test-sales`), execute these checks **on staging only** using VPS `.env` (`chmod 600`) and dashboard write-only encrypted inputs (NEVER paste keys in chat, Notion, git, or shell history):
1. **Gemini (`HttpGeminiAiGateway`):** Set `AI_PROVIDER=gemini` in staging `.env` (or enter merchant BYOK key via `/m2/shops/{shop}/secrets` as Owner). Trigger 1 catalog price query & 1 unknown query on a test shop -> confirm grounded price reply + `HUMAN` handoff on unknown; run `grep` over `storage/logs/laravel.log` and `audit_logs` confirming **zero** `AIza` / key substrings.
2. **Meta Messenger & WhatsApp Webhooks:** Configure `META_APP_SECRET`, `META_VERIFY_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN` in staging `.env`. Verify `GET /m2/webhooks/{messenger,whatsapp}` hub challenge returns `200`; send unsigned `POST` confirming `403` before parse; send signed Meta test webhook confirming `202` queued, single `webhook_events` row, and duplicate delivery returning `200 ignored_duplicate`.
3. **External Merchant HTTPS API (`D1`/`P06`):** Register a test HTTPS `ProductSource` (`authority_mode=external_api`) with encrypted `api_token` & `webhook_secret` via `PUT /m2/shops/{shop}/product-sources/{source}` -> confirm response returns only `has_api_token: true` / `has_webhook_secret: true`; execute `/pull` + signed `/m2/webhooks/merchant/{id}` with v2 then stale v1 -> confirm v2 applies, v1 records `ignored_stale`, and manual overwrite returns `422`.
4. **Outbound 24h Window & Graph Transport:** Confirm manual reply on >24h Messenger/WhatsApp thread records `delivery_status=skipped_window_expired` without infinite retry (`CI-06`); real Graph/WhatsApp outbound HTTP transport wiring is a separate M3 task behind `OutboundReplySender`.

### Condition 2 — v1 Coexistence, Cutover & Rollback Strategy
- **Current Coexistence (Safe Today):** M2 schema (`database/migrations/m2/`, 25 tables) and routes (`/m2/*`) are isolated from legacy v1 migrations and routes (`164/164` v1 PHPUnit tests green). **Corrected 2026-12-28:** the two cannot share one database (both create `products`). With a separate database, deploying M2 code alongside v1 does **not** disturb existing v1 endpoints or Python demo (`sales.topukhan.pro.bd`).
- **Phased Cutover (Zero Auto-Cutover):**
  1. **Phase 1 (Staging M2 DB):** Provision dedicated MariaDB/MySQL 8.4 database (`ai_sales_m2_staging`) and run `database/migrations/0001_*` + `database/migrations/m2/`. Run live external API verification (Condition 1) + Topu UI review (Condition 3).
  2. **Phase 2 (Data Strategy Decision):** Topu decides whether existing staging/v1 merchant catalog is migrated into M2 tables or re-onboarded cleanly (Python demo stays archived per `PRODUCTION_CUTOVER.md`).
  3. **Phase 3 (Production Cutover — Explicit Approval Only):** Mirror staging beside production (`PRODUCTION_CUTOVER.md` + `M2_DEPLOYMENT_AND_ROLLBACK_RUNBOOK.md`), switch nginx keeping `.bak` site config for instant rollback, never execute `tools/prod-cutover.sh --execute` without Topu's signed window.

### Condition 3 — Topu Local UI Review Gate
- M2.6 delivered a minimal functional D3 inbox (`platform/resources/views/m2/inbox.blade.php`, `platform/resources/js/components/M2Inbox.vue`) with zero design overhaul, respecting Topu's local UI ownership.
- **Gate:** Before public merchant launch (M3), Topu reviews and applies final visual design locally across Dashboard + M2 Inbox + Orders views, followed by mobile (`390px`) & desktop zero-overflow visual checks.

### Condition 4 — Redis & Production Config Verification
Verified directly against `platform/config/{cache,queue,database,session,logging,rate_limits,webhooks}.php` and `platform/.env.example`:
- **Redis DB Isolation (`database.php`):** `default` connection uses `REDIS_DB=0` (queues & locks); `cache` connection uses `REDIS_CACHE_DB=1` (rate-limit counters & cache) with `max_retries=3` and `decorrelated_jitter` backoff.
- **Queue Timeout Safety (`queue.php`):** `retry_after=90` (`database` & `redis`) is strictly greater than all M2 job `$timeout=30` -> prevents duplicate mid-flight job redelivery.
- **Production Gaps Identified & Documented:**
  1. **`php8.3-redis` extension:** Absent in this local sandbox (`php -m` has `bcmath`, `curl`, `openssl`, `pdo_mysql`). Before setting `CACHE_STORE=redis` / `QUEUE_CONNECTION=redis` on VPS, install `php8.3-redis` and `redis-server` (`bind 127.0.0.1`, `requirepass`, `maxmemory-policy noeviction` for queue DB 0). Until installed, `database` driver works safely for low-traffic staging only.
  2. **Env Template Sync:** Updated `platform/.env.example` with blank secret-free M2.5/production keys (`META_*`, `WHATSAPP_*`, `WEBHOOK_REPLAY_WINDOW_SECONDS=300`, `WEBHOOK_QUEUE=default`, `REDIS_CACHE_DB=1`, `SESSION_SECURE_COOKIE`, `LOG_DAILY_DAYS=14`) and enforced via automated test in `ReleaseGateArchitectureAndParityTest`.
  3. **Hardened Production Env Required:** `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=daily`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`.

---

## 3. Release-Readiness Checklist (`PASS` vs `BLOCKED`)

| Gate | Category | Status | Evidence / Blocker |
|---|---|---|---|
| M2.1–M2.9 Architecture, Code & Security Gates | Engineering | **WITHDRAWN** | Nodes were Reviewer-approved, but the review of 2026-12-28 found defects in behaviour (gate report §0) |
| Full MySQL 8.4 Suite + 25-Table Migrate/Rollback/Remigrate | Engineering | **PASS** | `phpunit.m2.xml` (`39/39` tests incl. prod/Redis config audit) + explicit rollback/remigrate on MySQL 8.4 |
| Legacy v1 Regression (`164/164`) & Vite Build | Engineering | **PASS** | `phpunit.xml` `164/164` (1430 assertions) + `npm run build` |
| Static, Style, Dependency Audit & Secret Hygiene | Engineering | **PASS** | Pint `--test`, `php -l`, max M2 file `294` lines, `composer audit` `0` advisories, secret scan `0` hits (487 files + git history + `laravel.log`) |
| Engineering OS Validator, Evals & Cutover Script Syntax | Engineering | **PASS** | `validate.py`, `test_validator.py` `6/6`, `run_fake.py`, `eval/run_eval.py` `6/6`, `bash -n tools/prod-cutover.sh` |
| Operational Deployment, Migration & Rollback Runbook | Operations | **NEEDS UPDATE** | [Runbook](../operations/M2_DEPLOYMENT_AND_ROLLBACK_RUNBOOK.md) describes a `P03` scheduler that does not exist in code; never practised |
| Live External API Verification (Gemini / Meta / WhatsApp / Merchant HTTPS) | Staging Env | **BLOCKED-ENV** | Requires staging VPS `.env` & owner test credentials per §2 Condition 1 (zero secrets in repo/sandbox) |
| Redis & `php8.3-redis` Provisioning on Staging/Prod VPS | Staging Env | **BLOCKED-ENV** | Requires VPS package install + `redis-server` `127.0.0.1` + load verification before production traffic |
| Live Outbound Graph/WhatsApp Delivery Adapter (`OutboundReplySender`) | M3 Scope | **BLOCKED-SCOPE** | `SafeManualReplySender` enforces 24h window & records `queued`/`skipped_window_expired`; live Graph HTTP transport scheduled in M3 |
| Topu Final UI Design Review & Mobile/Desktop Visual Check | Owner Gate | **BLOCKED-OWNER** | Topu owns final dashboard/inbox visual design locally |
| M2 Merge to `main`, Staging Deploy & Production Cutover Approval | Owner Gate | **BLOCKED-OWNER** | Requires M2.10 Reviewer approval + explicit Topu sign-off (zero auto-merge/auto-deploy) |

---

## 4. Open Risks & Required Owner Decisions (Topu)

1. **M2 Milestone Sign-Off & Merge to `main`:** Approve merging verified M2 branch (`m2/node-2-10-release-readiness`) into `main` (preserving `archive/pre-rebuild-v1` tag at `711f55e`).
2. **Staging Provisioning & Live Credentials Window:** Approve provisioning `ai_sales_m2_staging` + `php8.3-redis` + `redis-server` on staging VPS and supply test Gemini / Meta / WhatsApp credentials directly into VPS `.env` (`chmod 600`) for Condition 1 live verification.
3. **v1 -> M2 Data Migration vs Fresh Onboarding:** Decide whether existing v1 staging/demo catalog rows are imported into M2 tables or re-entered cleanly.
4. **Final UI Styling Ownership & M3 Scope:** Confirm Topu's local UI design pass schedule and authorize M3 priorities (live outbound Graph/WhatsApp delivery, unified M2 dashboard/orders UI, staging smoke).
5. **Production Operations Policy (Open since M0):** Confirm SMTP provider (password reset emails), automated DB backup frequency/retention, alert destination for `failed_jobs` / 5xx spikes, and future production cutover window.
