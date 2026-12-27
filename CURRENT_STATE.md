# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Nodes 2.1, 2.2, 2.3 & 2.4 APPROVED; Node 2.5 submitted**)
- **Current phase:** M2 Node **2.5 — Webhook Ingestion** (async queued ingestion, raw-body HMAC verify before JSON parse, replay window + DB-enforced dedup/idempotency, tenant-safe server routing ignoring payload tenant IDs, `TenantAwareJob` workers with `EnsureJobTenantContext` `finally` reset, retries/timeouts/sanitized failed handlers, ordering protection, and `HUMAN`/closed-blocked automation guard) on `m2/node-2-5-webhooks`; **Node 2.6 paused until Reviewer approves 2.5**
- **Active branch:** `m2/node-2-5-webhooks` (branched from approved `m2/node-2-4-merchant-integration` `29453c3`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `29453c3` on `m2/node-2-4-merchant-integration` (`engineering-os` `52079078534`, `ci` `52079078567` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero UI changes, zero secrets, zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Node 2.1 (`b724f40`):** APPROVED (`docs/project/M2_IMPLEMENTATION_INVENTORY.md`).
- **M2 Node 2.2 (`d5eac82`, CI PASS `52071634118` & `52071634084`):** APPROVED (25 tables, 25 modular models, MySQL 8.4 `NT-08` & rollback tests).
- **M2 Node 2.3 (`3c38477`, CI PASS `52077172199` & `52077172114`):** APPROVED (fail-closed `User::currentMerchant()`, `TenantContext`/`ShopContext`, D2 `RoleScopeAuthorizer`/`M2Policy`, `EnsureJobTenantContext`, `NT-01`–`NT-07`).
- **M2 Node 2.4 (`29453c3`, CI PASS `52079078534` & `52079078567`):** APPROVED (`ProductSource` abstraction, D1/P06 external HTTPS vs internal DB, Flow C `StaleEventGuard`, `AuthoritativeCatalogQueryService`, MySQL 8.4 tests).
- **M2 Node 2.5 — Webhook Ingestion (`m2/node-2-5-webhooks`):**
  - Added `platform/config/webhooks.php` (secret-free env config) & `HmacSignatureVerifier` (constant-time `hash_equals` SHA-256 + timestamp replay-window verification).
  - Added pre-parse HMAC middleware (`VerifyMetaWebhookSignature`, `VerifyMerchantWebhookSignature`) returning `403` BEFORE JSON parsing with zero DB writes, zero jobs, and zero secret leaks.
  - Added `WebhookIngestionService` & thin `WebhookIngestionController` + routes in `platform/routes/m2.php` + CSRF exemption in `platform/bootstrap/app.php`: server-side channel/source resolution (`page_id`, `phone_number_id`, `{productSource}`), forged payload `tenant_id`/`shop_id` stripped & ignored, unknown channels dropped `200`, Messenger echoes & WhatsApp status callbacks handled with zero AI jobs, DB-enforced unique dedup returning `200`/`ignored_duplicate` with zero duplicate jobs, D1 `409` on `internal` merchant webhooks.
  - Added `TenantAwareJob` workers (`ProcessChannelWebhookJob`, `ProcessMerchantSyncWebhookJob`) with `EnsureJobTenantContext` (`finally` reset + cross-tenant abort/audit), `$tries=3`/`$timeout=30`/`$backoff=[5,15,60]`, sanitized `failed()` handlers (zero secrets), conversation `lockForUpdate` ordering protection, `InboundAutomationDispatcher` contract + `GuardedAutomationDispatcher` enforcing `P02` `HUMAN` & `CLOSED` pre-send lock recheck.
  - Authored MySQL 8.4 `WebhookSignatureAndRoutingTest.php` and `WebhookWorkerIsolationTest.php`.

## Active Work
- Completing M2.5 final verification, pushing `m2/node-2-5-webhooks`, confirming green GitHub Actions CI (`engineering-os` & `ci` incl. `m2-mysql` + `platform`), and submitting M2.5 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.5)
- **M2.6:** D3 Inbox (`handoff` indicator, unanswered count, takeover status, timeout/apology status).
- **M2.7–M2.10:** AI + handoff + policy grounding, orders/payments, full tests/CI, M2 final review.

## Blockers
- **M2.6 paused on:** Reviewer approval of M2.5 (webhook handlers/jobs/middleware/MySQL 8.4 tests/CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (`InboundAutomationDispatcher` defaults to `GuardedAutomationDispatcher` in M2.5 and delegates to the full AI orchestrator in M2.7 while preserving `HUMAN`/`CLOSED` lock guards).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1–M2.4 approved; M2.5 webhook ingestion on `m2/node-2-5-webhooks`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.5 local checks:** Real MySQL 8.4 `WebhookSignatureAndRoutingTest` + `WebhookWorkerIsolationTest` (`6/6` tests), v1 `164/164` PHPUnit suite, Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `23/23` M2 MySQL 8.4 suite & GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1–M2.4 APPROVED; M2.5 awaits Reviewer approval before M2.6.

## Next Action
1. Confirm post-split MySQL 8.4 M2.5 tests + Pint + validator pass, push `m2/node-2-5-webhooks`, and verify green GitHub Actions CI.
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.5 review.
