# M2 Security, Integration & Release-Gate Report (`M2_RELEASE_GATE_REPORT.md`)

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Milestone / Node:** `M2 — Technical Foundation`, **Node 2.9 (Security / Integration / Release-Gate)**
- **Branch:** `m2/node-2-9-release-gate` (built incrementally across Reviewer-approved Nodes `2.1`–`2.8`; `main` untouched at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`)
- **Database Authority:** Real **MySQL 8.4** (both local Docker `127.0.0.1:3307` and GitHub Actions `m2-mysql` service); SQLite is used only for legacy v1 regression parity (`164/164`).
- **Deployment / Production Status:** **Not deployed.** External `test-sales` and `sales` servers untouched; `tools/prod-cutover.sh` not executed; **M2.10 not started.**

---

## 1. Security & Threat-Boundary Matrix

| Threat / Control Domain | Mandatory Rule / ADR | Enforcing Mechanism | Deterministic Verification (Real MySQL 8.4) | Status |
|---|---|---|---|---|
| **Unauthenticated / Missing Tenant** | `ADR 0006` (`NT-01`) | `auth` + fail-closed `ResolveTenantContext` (`401`/`403`, zero `first()` fallback); v1 `User::currentMerchant()` + `EnsureCurrentMerchant` (`403`) | `AuthRoleIsolationTest::test_nt01_*`, v1 `TenancyIsolationTest` & `SecurityAuditTest` | PASS |
| **Cross-Tenant Isolation (App + DB)** | `ADR 0006` (`NT-02`, `NT-08`) | Server-session `TenantContext` (`404` cross-tenant); MySQL 8.4 composite `(id, tenant_id)` / `(shop_id, tenant_id)` FKs across all 25 tables | `DatabaseSchemaIsolationTest::test_nt08_*`, `AuthRoleIsolationTest::test_nt02_*`, `MinimalInboxTest`, `OrderAndPaymentLifecycleTest`, `MerchantIntegrationTest` | PASS |
| **Client Payload `tenant_id`/`shop_id` Tampering** | `ADR 0006` (`NT-03`, `CI-07`) | Ignored & stripped across HTTP controllers, webhooks, and `AiToolAllowlistValidator` | `AuthRoleIsolationTest::test_nt02_and_nt03_*`, `WebhookSignatureAndRoutingTest`, `AiOrchestrationSafetyTest` | PASS |
| **Role × Shop & Cross-Shop IDOR (`D2`)** | `ADR 0006` (`NT-04`–`NT-06`, `P08`) | `ResolveShopContext` (`404`) + default-deny `RoleScopeAuthorizer`/`M2Policy`; `Staff` `403` on secrets/channels/sources/policies/catalog write/payment verify/team/audit; `Admin` `403` on Owner/tenant delete | `AuthRoleIsolationTest::test_nt04_*`, `test_nt06_*`, `MinimalInboxTest`, `OrderAndPaymentLifecycleTest`, `ReleaseGateArchitectureAndParityTest` | PASS |
| **Queued Worker Isolation & `finally` Reset** | `ADR 0006` (`NT-07`) | `TenantAwareJob` + `EnsureJobTenantContext` validates shop & target entity, audits `job.tenant_mismatch` on mismatch, clears `ContextStore` in `finally` | `AuthRoleIsolationTest::test_nt07_*`, `WebhookWorkerIsolationTest`, `HandoffAndPreSendRecheckTest` | PASS |
| **Webhook Pre-Parse HMAC & Replay/Dedup** | `ADR 0009` (`OS-07`, `OS-08`, `CI-02`–`CI-04`) | `VerifyMetaWebhookSignature` & `VerifyMerchantWebhookSignature` verify raw body (`hash_equals`) + ≤300s timestamp window BEFORE JSON parse (`403`); MySQL unique keys reject replays/duplicates (`200 ignored_duplicate`, 0 jobs) | `WebhookSignatureAndRoutingTest`, `WebhookWorkerIsolationTest` | PASS |
| **`HUMAN` / `CLOSED` Blocks AI & Pre-Send Recheck** | `ADR 0007` (`P02`, `CH-02`, `CH-03`) | Pre-generation block (0 AI calls) + `DB::transaction` `lockForUpdate` pre-send recheck aborting on in-flight takeover/close/merchant reply; `InboxActionService` blocks manual replies on `AI` or `CLOSED` | `WebhookWorkerIsolationTest`, `MinimalInboxTest`, `HandoffAndPreSendRecheckTest` | PASS |
| **`P03` Timeout Single Apology & No Auto-AI** | `ADR 0007` (`P03`, `CH-04`–`CH-06`) | `HandoffTimeoutService` + `ProcessHandoffTimeoutJob` unique `handoff_apology:{conv}:{ep}`, `first_human_reply_at` suppression, 24h window guard, NEVER switches `HUMAN -> AI` | `HandoffAndPreSendRecheckTest::test_ch04_ch05_ch06_*` | PASS |
| **Merchant Authority & Stale Protection (`D1`/`P06`)** | `ADR 0009` (`OS-06`, `OS-09`, Flow C) | `external_api` blocks manual overwrite (`422`); `internal` blocks external sync (`409`); `StaleEventGuard` (`source_version` strictly authoritative, clock skew safe); outage fails closed (`503`) | `MerchantIntegrationTest`, `WebhookWorkerIsolationTest`, `OrderAndPaymentLifecycleTest` | PASS |
| **Policy Grounding, Tool Allowlist & Output Guard** | `ADR 0008` (`P01`, `PA-01`–`PA-10`) | Missing/ambiguous refund -> `HUMAN`; `AiToolAllowlistValidator` blocks forbidden tools/args; `PostOutputPolicyGuard` blocks unbacked refund/discount/payment-verified claims; monotonic `policy_version` | `AiOrchestrationSafetyTest` | PASS |
| **Orders, `P04` Payments, `P05` Phone, `P07` Cancel** | `ADR 0009` (`OS-01`–`OS-05`, `OS-10`) | `bcmath` authoritative snapshots; idempotency key collapse; `P05` duplicate phone warning (non-blocking, no auto-merge); `P04` proof != verified (`Staff` `403`, Owner/Admin `lockForUpdate` verify); `P07` cancel-only + slot clearing + `405 DELETE` | `OrderAndPaymentLifecycleTest`, `ReleaseGateArchitectureAndParityTest` | PASS |
| **Route Middleware & Domain Purity** | `AGENTS.md` §4 | Every `m2/*` route programmatically verified for `auth`/`ResolveTenantContext`/`ResolveShopContext`/HMAC; `app/Domain/**` verified 0 imports of `Http`/`Infrastructure`/`Laravel\Ai` | `ReleaseGateArchitectureAndParityTest::test_every_m2_route_*` | PASS |
| **Secret Hygiene & Dependency Audit** | `SECURITY_BASELINE.md` (`CI-08`) | `encrypted` casts + `$hidden` + redacted `AiCredentials::__debugInfo()`; full tracked tree (487 files), full Git history (`git log --all -p`), and `laravel.log` scanned (`0` secret hits); `nesbot/carbon` patched `3.16.1 -> 3.17.0` (`composer audit`: 0 advisories) | `DatabaseSchemaIsolationTest`, `MerchantIntegrationTest`, `AiOrchestrationSafetyTest`, secret scan, `composer audit` | PASS |

---

## 2. 46-Spec Golden Traceability Matrix (`GOLDEN_TEST_SPECS.md`)

| Spec Group | Spec IDs | Covering Automated Tests |
|---|---|---|
| **Tenancy & Roles (`NT`)** | `NT-01`–`NT-07` | `platform/tests/M2/AuthRoleIsolationTest.php` (`6` MySQL 8.4 tests) |
| **DB Composite Isolation (`NT`)** | `NT-08` | `platform/tests/M2/DatabaseSchemaIsolationTest.php` (`6` MySQL 8.4 tests, incl. 25-table rollback/remigrate) |
| **Conversation & Handoff (`CH`)** | `CH-01`–`CH-10` | `HandoffAndPreSendRecheckTest.php` (`CH-02`–`CH-06`), `AiOrchestrationSafetyTest.php` (`CH-01`), `MinimalInboxTest.php` (`CH-06`–`CH-10`) |
| **Policy & AI Guards (`PA`)** | `PA-01`–`PA-10` | `platform/tests/M2/AiOrchestrationSafetyTest.php` (`3` MySQL 8.4 tests) |
| **Orders, Payments & Sync (`OS`)** | `OS-01`–`OS-10` | `OrderAndPaymentLifecycleTest.php` (`OS-01`–`OS-05`, `OS-10`), `MerchantIntegrationTest.php` (`OS-06`, `OS-09`), `WebhookSignatureAndRoutingTest.php` & `WebhookWorkerIsolationTest.php` (`OS-06`–`OS-09`) |
| **Channel Integration (`CI`)** | `CI-01`–`CI-08` | `ReleaseGateArchitectureAndParityTest.php` (`CI-01` 3-channel parity), `WebhookSignatureAndRoutingTest.php` (`CI-02`, `CI-03`, `CI-04`, `CI-07`), `WebhookWorkerIsolationTest.php` (`CI-05`), `MinimalInboxTest.php` (`CI-06`), `DatabaseSchemaIsolationTest.php` & `MerchantIntegrationTest.php` (`CI-08`), plus v1 `WidgetAbuseTest` & `WidgetOrderFlowTest` (`CI-05`) |

---

## 3. Release-Gate Checklist

- [x] **25-table MySQL 8.4 `migrate:fresh` -> `migrate:rollback --step=7` -> `migrate`** verified locally and in CI (`m2-mysql`).
- [x] **Full M2 MySQL 8.4 test suite (`phpunit.m2.xml`, 10 test classes)** green with zero skipped/weakened safeguards.
- [x] **Legacy v1 regression suite (`phpunit.xml`, `164/164` tests)** green with `User::currentMerchant()` fail-closed fix intact.
- [x] **Frontend production build (`npm run build`)** green (minimal functional D3 `M2Inbox.vue` + existing v1 assets).
- [x] **Code style & static checks (`Pint --test`, `php -l`, file size <= 300 lines/file)** green across all M2 production files (max 294 lines).
- [x] **Dependency security (`composer audit`)** clean (`0` advisories after patching `nesbot/carbon` `3.16.1 -> 3.17.0`).
- [x] **Secret & log scan** clean (`0` hits in 487 tracked files, full Git history, and `platform/storage/logs/laravel.log`).
- [x] **Engineering OS validator & Python evals** (`validate.py`, `test_validator.py` `6/6`, `run_fake.py`, `eval/run_eval.py` `6/6`) green.
- [x] **GitHub Actions CI (`engineering-os` & `ci` incl. `validate`, `platform`, `m2-mysql`)** green on pushed HEAD.
- [x] **Preservation & Deployment Safety:** `main` untouched (`c5cfc0a`), `archive/pre-rebuild-v1` intact (`711f55e`), zero deploy to `test-sales`/`sales`.

---

## 4. Known Issues, Limitations & Deferred Scope (Honest Disclosure)

1. **Live external provider calls untested in sandbox:** Real outbound Gemini API calls (`HttpGeminiAiGateway`), live Meta Graph/WhatsApp outbound HTTP delivery (`OutboundReplySender`), and live merchant external APIs are verified via deterministic `Http::fake` transport/header/timeout/JSON assertions only — zero real credentials exist in this environment.
2. **Coexistence vs v1 Cutover:** M2 tables (`database/migrations/m2/`) and routes (`/m2/*`) coexist cleanly alongside v1 migrations/routes (`164/164` green). Final cutover, staging deployment, and legacy Python retirement remain gated on **M2.10** review + **Topu's explicit approval**.
3. **Final Dashboard UI Design:** Per Topu & Reviewer instructions, M2.6 delivered a minimal functional D3 inbox (`M2Inbox.vue`, `m2/inbox.blade.php`) with zero design overhaul; Topu owns the final UI design pass locally.
4. **`laravel/ai` SDK Decision:** Rejected in M2.7 per primary-source spike (`laravel/ai v1.7.0` singleton worker BYOK key retention in `AiManager::$onDemandProviders`/`$instances` + `config/ai.php` collision); stateless thin `HttpGeminiAiGateway` sits behind `AiGatewayContract` for clean future swap if needed.
5. **Runtime Rate-Limit Store Under Load:** Cache-backed rate limiters use database/file cache in default config; verify Redis/cache backend sizing during staging/cutover planning (deferred to M3/operations).
