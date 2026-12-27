# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.5 (Webhook Ingestion)

> **Status:** M2.1, M2.2, M2.3 & M2.4 **APPROVED** (`29453c3`); **M2.5 AUTHORIZED** (`async ingestion, HMAC verify before parse, tenant-safe routing, idempotency/dedup, TenantAwareJob explicit tenant/shop + finally reset, retries/timeouts/failed jobs, ordering + duplicate protection, tests invalid sig/replay/duplicate/cross-tenant, HUMAN-blocked cannot trigger automated sending. Never process unverified, never trust payload tenant IDs, no duplicate business actions, no secrets in logs, preserve P01-P08/ADRs.`). **M2.6 NOT started.**

## 1. Objective
Implement async, HMAC-verified-before-parse webhook ingestion for Messenger, WhatsApp, and external merchant catalog sync with server-side tenant routing, replay & DB-enforced dedup protection, `TenantAwareJob` workers under `EnsureJobTenantContext` (`finally` reset), retry/timeout/sanitized failure handling, ordering protection, and strict `HUMAN`/`CLOSED` automated-send blocking.

## 2. Business Context
- Enforces `ADR 0006` (`NT-07` worker isolation), `ADR 0007` (`P02` `HUMAN` blocks AI, pre-send recheck), `ADR 0009` (`OS-06`–`OS-09`), and `CRITICAL_FLOWS.md` (`CI-02`, `CI-03`, `CI-04`, `CI-07`).

## 3. Requirements (Reviewer M2.5 Checklist)
1. **HMAC verify BEFORE JSON parse (`CI-02`, `OS-07`):** `VerifyMetaWebhookSignature` & `VerifyMerchantWebhookSignature` verify raw body (`$request->getContent()`) via constant-time `HmacSignatureVerifier::verifySha256` / `verifyTimestampedSha256` BEFORE controller JSON parsing; missing/invalid signatures or stale replay timestamps (>300s) return `403` with zero DB writes, zero jobs, and zero secret leaks.
2. **Tenant-safe server routing (`CI-07`):** Messenger resolves active `Channel(type=messenger, external_identifier=page_id)`; WhatsApp resolves active `Channel(type=whatsapp, external_identifier=phone_number_id)`; Merchant Sync uses middleware-verified `ProductSource` from route `{productSource}`. Forged `tenant_id`/`shop_id` fields in payloads are ignored & stripped; unknown/inactive channels drop cleanly (`200`) with zero rows/jobs.
3. **Async ingestion & DB-enforced idempotency/dedup (`CI-03`, `OS-08`):** `WebhookIngestionService` persists verified `webhook_events` guarded by MySQL composite unique keys (`uq_we_channel_dedup`, `uq_we_source_dedup`), catches `1062` duplicates cleanly returning `200`/`ignored_duplicate` with zero jobs dispatched, and dispatches queued `TenantAwareJob`s returning fast `202` (zero sync LLM/Graph I/O). Messenger echoes & WhatsApp status callbacks create zero customer messages and zero AI jobs (`CI-04`).
4. **`TenantAwareJob` workers, retries/timeouts/failed jobs & ordering (`NT-07`, `OS-09`):** `ProcessChannelWebhookJob` and `ProcessMerchantSyncWebhookJob` implement `TenantAwareJob` with `EnsureJobTenantContext` (`finally` clear + cross-tenant `job.tenant_mismatch` abort), `$tries=3`/`$timeout=30`/`$backoff=[5,15,60]`, sanitized `failed()` handlers (zero secrets), `lockForUpdate` idempotency & conversation timestamp monotonicity (`out_of_order` flag without regression), and Flow C `StaleEventGuard` via `CatalogSyncService`.
5. **`HUMAN`-blocked & `CLOSED` cannot trigger automated sending (`P02`, `CH-01`, `CI-05`):** `ProcessChannelWebhookJob` audits `ai.reply_blocked_human` / `ai.reply_blocked_closed` and never invokes `InboundAutomationDispatcher` when `handling_mode !== 'ai'` or `inbox_status === 'closed'`; default `GuardedAutomationDispatcher` re-checks `Conversation` under `lockForUpdate` before dispatch.

## 4. Proposed Changes (`m2/node-2-5-webhooks` from `29453c3`)
- **Config, Domain & Middleware:** `platform/config/webhooks.php`, `platform/app/Domain/Channels/Services/HmacSignatureVerifier.php`, `platform/app/Domain/Conversations/Contracts/InboundAutomationDispatcher.php`, `platform/app/Http/Middleware/M2/{VerifyMetaWebhookSignature,VerifyMerchantWebhookSignature}.php`.
- **Application, Jobs, Controller & Routing:** `platform/app/Application/Channels/WebhookIngestionService.php`, `platform/app/Application/Channels/Jobs/{ProcessChannelWebhookJob,ProcessMerchantSyncWebhookJob}.php`, `platform/app/Application/Conversations/GuardedAutomationDispatcher.php`, `platform/app/Http/Controllers/M2/WebhookIngestionController.php`, `platform/app/Providers/AppServiceProvider.php`, `platform/bootstrap/app.php`, `platform/routes/m2.php`.
- **MySQL 8.4 Tests:** `platform/tests/M2/{WebhookSignatureAndRoutingTest,WebhookWorkerIsolationTest}.php`.

## 5. Affected Modules
- `Channels` (verification, ingestion, queued jobs), `Conversations` (`InboundAutomationDispatcher` contract + `GuardedAutomationDispatcher`), `Http/Middleware/M2`, `Http/Controllers/M2/WebhookIngestionController`, `routes/m2.php`, `bootstrap/app.php`, `config/webhooks.php`, `AppServiceProvider`, `tests/M2/*`, and handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), M2.2–M2.4 schema/auth/catalog logic, v1 code/views, `tools/*`, legacy Python.

## 6. Architectural Implications
- Completes the async, tenant-safe, HMAC-verified ingestion pipeline cleanly ahead of M2.6 (D3 Inbox) and M2.7 (AI + Handoff plugging into `InboundAutomationDispatcher`).

## 7. Risks
- Outbound Graph/WhatsApp sending and real AI orchestration belong to M2.6–M2.7; in M2.5 `GuardedAutomationDispatcher` performs only the locked eligibility recheck and audit without outbound network calls.

## 8. Research References
- Implemented strictly from accepted `ADR 0006`, `ADR 0007`, `ADR 0009`, `CRITICAL_FLOWS.md`, and `GOLDEN_TEST_SPECS.md` (`CI-02`–`CI-04`, `CI-07`, `OS-06`–`OS-09`, `NT-07`).

## 9. Test Strategy
- Real MySQL 8.4 (`phpunit.m2.xml`): `WebhookSignatureAndRoutingTest` (invalid/missing HMAC `403` before JSON parse, hub challenge, replay window `403`, duplicate `mid`/merchant dedup, forged `tenant_id`/`shop_id` ignored, unknown channel drop, Messenger echo & WhatsApp status no-op) + `WebhookWorkerIsolationTest` (`HUMAN`/`CLOSED` block automated sending, `GuardedAutomationDispatcher` lock recheck, out-of-order monotonicity, Flow C stale ordering, D1 internal `409`, cross-tenant job abort, `finally` reset, sanitized `failed()` handler).
- Legacy v1 regression (`phpunit.xml`): all 164 v1 PHPUnit tests pass.
- Style & governance: Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** `config/webhooks.php`, `HmacSignatureVerifier`, `VerifyMetaWebhookSignature`, `VerifyMerchantWebhookSignature`, `WebhookIngestionService`, `WebhookIngestionController`, `ProcessChannelWebhookJob`, `ProcessMerchantSyncWebhookJob`, `InboundAutomationDispatcher`, `GuardedAutomationDispatcher`, route/CSRF/provider wiring, and MySQL 8.4 tests.
- **Tests written:** `WebhookSignatureAndRoutingTest.php` (4 tests) + `WebhookWorkerIsolationTest.php` (2 tests) covering invalid sig, replay, duplicate, cross-tenant, echo/status, `HUMAN`/`CLOSED` blocks, ordering, stale sync, worker `finally` reset, and failed job sanitization.
- **Tests executed & passed:** Real MySQL 8.4 M2.5 tests + v1 `164/164` PHPUnit + Pint `--test` + `validate.py` + `test_validator.py` + `run_fake.py` + `eval/run_eval.py`; full `23/23` M2 MySQL 8.4 CI run IDs recorded in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** D3 inbox endpoints, live AI/policy orchestration, outbound Graph delivery, orders/payments (deferred to M2.6–M2.8).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.6).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.5.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.5 (webhook handlers/jobs/middleware/MySQL 8.4 tests/green CI) and authorize **M2.6**.
