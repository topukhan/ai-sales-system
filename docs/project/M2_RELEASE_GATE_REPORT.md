# M2 Security, Integration & Release-Gate Report (`M2_RELEASE_GATE_REPORT.md`)

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Milestone / Node:** `M2 — Technical Foundation`, **Node 2.9 (Security / Integration / Release-Gate)**
- **Branch:** `m2/node-2-9-release-gate` (built incrementally across Reviewer-approved Nodes `2.1`–`2.8`; `main` untouched at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`)
- **Database Authority:** Real **MySQL 8.4** (both local Docker `127.0.0.1:3307` and GitHub Actions `m2-mysql` service); SQLite is used only for legacy v1 regression parity (`164/164`).
- **Deployment / Production Status:** **Not deployed.** External `test-sales` and `sales` servers untouched; `tools/prod-cutover.sh` not executed; **M2.10 not started.**

---

## 0. Correction (2026-12-28) — read this first

The [v2 review](../reviews/V2_ARCHITECTURE_REVIEW.md) ran M2 and found that several `PASS` marks below do not hold. The M2 tests do pass (39/39), but many call a service directly and never check what a customer receives. **M2 is not release-ready.** Statuses in section 1 are corrected in place; sections 2 and 3 are kept as the record of what was claimed.

| Verdict | Count | Spec IDs |
|---|---:|---|
| **Holds**, tested at the entry point | 17 | `NT-01`–`NT-06`, `NT-08`, `CH-09`, `CH-10`, `PA-08`, `OS-01`, `OS-02`, `OS-06`, `OS-07`, `OS-10`, `CI-02`, `CI-04` |
| **Holds as written, but a related defect was found** | 4 | `OS-04`, `OS-08`, `CI-03`, `CI-08` |
| **Service level only**, not proven from the entry point | 12 | `NT-07`, `CH-02`, `CH-03`, `CH-05`, `CH-06`, `CH-07`, `PA-02`, `PA-05`, `PA-06`, `PA-10`, `OS-09`, `CI-06` |
| **Does not hold** | 12 | `CH-01`, `CH-04`, `CH-08`, `PA-01`, `PA-03`, `PA-04`, `PA-07`, `PA-09`, `OS-05`, `CI-01`, `CI-05`, `CI-07` |
| **Rule changed by Topu** | 1 | `OS-03` |

| Spec | Why it does not hold, or what was found | Replaced by |
|---|---|---|
| `CH-01`, `PA-01`, `PA-03` | Work in English. A Bangla refund request without a policy is not handed off. No notice is sent | AC-R3-06, 07; AC-R2-11 |
| `CH-04` | Nothing schedules or dispatches the timeout job, and nothing sends the apology | AC-R2-12 |
| `CH-08`, `OS-05` | The change is rejected, but the audit row is rolled back with it (reproduced for order approval and manual reply) | AC-R1-11 |
| `PA-04` | A typed payment claim is recorded. A screenshot, which the spec names, is dropped | AC-R4-19 |
| `PA-07` | An order with no delivery area is priced at 0.00. A crash in the AI step gives no reply and no handoff. Broken AI output has no test | AC-R4-10; AC-R2-07, 08; AC-R3-11 |
| `PA-09` | The guard only knows English. Bangla and Banglish promises and a wrong price pass | AC-R3-03, 04 |
| `CI-01` | The test creates the rows and the order itself. M2 has no website endpoint | AC-R4-01, R5-01, R6-01 |
| `CI-05` | M2 has no website endpoint. The tests named belong to v1 | AC-R5-02, 03 |
| `CI-07` | Unknown channels are dropped, but the required audit row is never written (read in code) | AC-R2-29 |
| `OS-04` | Verifying with no amount marks the full total as paid | AC-R4-16 |
| `OS-08`, `CI-03` | Duplicates are ignored, but if the queue fails first, the retry counts as a duplicate and the event is lost. Reproduced for Messenger; the merchant sync path has the same code and was only read | AC-R2-03 to 06; AC-R7-05 |
| `CI-08` | Storage is safe, but an OpenAI key is sent to Google | AC-R3-15 |

No M2 test uses two connections at once, so every "concurrent" claim is untested. "Coexists with v1" is true for routes and code, but **false for the database**: both create `products`, and migrating both into one database fails.

## 1. Security & Threat-Boundary Matrix

| Threat / Control Domain | Mandatory Rule / ADR | Enforcing Mechanism | Deterministic Verification (Real MySQL 8.4) | Status |
|---|---|---|---|---|
| **Unauthenticated / Missing Tenant** | `ADR 0006` (`NT-01`) | `auth` + fail-closed `ResolveTenantContext` (`401`/`403`, zero `first()` fallback); v1 `User::currentMerchant()` + `EnsureCurrentMerchant` (`403`) | `AuthRoleIsolationTest::test_nt01_*`, v1 `TenancyIsolationTest` & `SecurityAuditTest` | PASS |
| **Cross-Tenant Isolation (App + DB)** | `ADR 0006` (`NT-02`, `NT-08`) | Server-session `TenantContext` (`404` cross-tenant); MySQL 8.4 composite `(id, tenant_id)` / `(shop_id, tenant_id)` FKs across all 25 tables | `DatabaseSchemaIsolationTest::test_nt08_*`, `AuthRoleIsolationTest::test_nt02_*`, `MinimalInboxTest`, `OrderAndPaymentLifecycleTest`, `MerchantIntegrationTest` | PASS |
| **Client Payload `tenant_id`/`shop_id` Tampering** | `ADR 0006` (`NT-03`, `CI-07`) | Ignored & stripped across HTTP controllers, webhooks, and `AiToolAllowlistValidator` | `AuthRoleIsolationTest::test_nt02_and_nt03_*`, `WebhookSignatureAndRoutingTest`, `AiOrchestrationSafetyTest` | PARTLY: tampering is ignored; `CI-07` audit row is missing |
| **Role × Shop & Cross-Shop IDOR (`D2`)** | `ADR 0006` (`NT-04`–`NT-06`, `P08`) | `ResolveShopContext` (`404`) + default-deny `RoleScopeAuthorizer`/`M2Policy`; `Staff` `403` on secrets/channels/sources/policies/catalog write/payment verify/team/audit; `Admin` `403` on Owner/tenant delete | `AuthRoleIsolationTest::test_nt04_*`, `test_nt06_*`, `MinimalInboxTest`, `OrderAndPaymentLifecycleTest`, `ReleaseGateArchitectureAndParityTest` | PASS |
| **Queued Worker Isolation & `finally` Reset** | `ADR 0006` (`NT-07`) | `TenantAwareJob` + `EnsureJobTenantContext` validates shop & target entity, audits `job.tenant_mismatch` on mismatch, clears `ContextStore` in `finally` | `AuthRoleIsolationTest::test_nt07_*`, `WebhookWorkerIsolationTest`, `HandoffAndPreSendRecheckTest` | SERVICE LEVEL ONLY (see §0) |
| **Webhook Pre-Parse HMAC & Replay/Dedup** | `ADR 0009` (`OS-07`, `OS-08`, `CI-02`–`CI-04`) | `VerifyMetaWebhookSignature` & `VerifyMerchantWebhookSignature` verify raw body (`hash_equals`) + ≤300s timestamp window BEFORE JSON parse (`403`); MySQL unique keys reject replays/duplicates (`200 ignored_duplicate`, 0 jobs) | `WebhookSignatureAndRoutingTest`, `WebhookWorkerIsolationTest` | PARTLY: signature and duplicates hold; event lost if the queue fails (`OS-08`, `CI-03`) |
| **`HUMAN` / `CLOSED` Blocks AI & Pre-Send Recheck** | `ADR 0007` (`P02`, `CH-02`, `CH-03`) | Pre-generation block (0 AI calls) + `DB::transaction` `lockForUpdate` pre-send recheck aborting on in-flight takeover/close/merchant reply; `InboxActionService` blocks manual replies on `AI` or `CLOSED` | `WebhookWorkerIsolationTest`, `MinimalInboxTest`, `HandoffAndPreSendRecheckTest` | SERVICE LEVEL ONLY (see §0) |
| **`P03` Timeout Single Apology & No Auto-AI** | `ADR 0007` (`P03`, `CH-04`–`CH-06`) | `HandoffTimeoutService` + `ProcessHandoffTimeoutJob` unique `handoff_apology:{conv}:{ep}`, `first_human_reply_at` suppression, 24h window guard, NEVER switches `HUMAN -> AI` | `HandoffAndPreSendRecheckTest::test_ch04_ch05_ch06_*` | **DOES NOT HOLD** (`CH-04`): never started, never sent |
| **Merchant Authority & Stale Protection (`D1`/`P06`)** | `ADR 0009` (`OS-06`, `OS-09`, Flow C) | `external_api` blocks manual overwrite (`422`); `internal` blocks external sync (`409`); `StaleEventGuard` (`source_version` strictly authoritative, clock skew safe); outage fails closed (`503`) | `MerchantIntegrationTest`, `WebhookWorkerIsolationTest`, `OrderAndPaymentLifecycleTest` | PASS |
| **Policy Grounding, Tool Allowlist & Output Guard** | `ADR 0008` (`P01`, `PA-01`–`PA-10`) | Missing/ambiguous refund -> `HUMAN`; `AiToolAllowlistValidator` blocks forbidden tools/args; `PostOutputPolicyGuard` blocks unbacked refund/discount/payment-verified claims; monotonic `policy_version` | `AiOrchestrationSafetyTest` | **DOES NOT HOLD** (`PA-01`, `03`, `04`, `07`, `09`): English only; tools do nothing |
| **Orders, `P04` Payments, `P05` Phone, `P07` Cancel** | `ADR 0009` (`OS-01`–`OS-05`, `OS-10`) | `bcmath` authoritative snapshots; idempotency key collapse; `P05` duplicate phone warning (non-blocking, no auto-merge); `P04` proof != verified (`Staff` `403`, Owner/Admin `lockForUpdate` verify); `P07` cancel-only + slot clearing + `405 DELETE` | `OrderAndPaymentLifecycleTest`, `ReleaseGateArchitectureAndParityTest` | PARTLY: `OS-04`, `OS-05` defects; `OS-03` rule changed |
| **Route Middleware & Domain Purity** | `AGENTS.md` §4 | Every `m2/*` route programmatically verified for `auth`/`ResolveTenantContext`/`ResolveShopContext`/HMAC; `app/Domain/**` verified 0 imports of `Http`/`Infrastructure`/`Laravel\Ai` | `ReleaseGateArchitectureAndParityTest::test_every_m2_route_*` | PASS |
| **Secret Hygiene & Dependency Audit** | `SECURITY_BASELINE.md` (`CI-08`) | `encrypted` casts + `$hidden` + redacted `AiCredentials::__debugInfo()`; full tracked tree (487 files), full Git history (`git log --all -p`), and `laravel.log` scanned (`0` secret hits); `nesbot/carbon` patched `3.16.1 -> 3.17.0` (`composer audit`: 0 advisories) | `DatabaseSchemaIsolationTest`, `MerchantIntegrationTest`, `AiOrchestrationSafetyTest`, secret scan, `composer audit` | PARTLY: storage holds; a key can go to the wrong provider (`CI-08`) |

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
2. **Coexistence vs v1 Cutover:** M2 tables (`database/migrations/m2/`) and routes (`/m2/*`) were described as coexisting with v1. **Corrected 2026-12-28:** true for routes and code; false for one shared database. Final cutover, staging deployment, and legacy Python retirement remain gated on **M2.10** review + **Topu's explicit approval**.
3. **Final Dashboard UI Design:** Per Topu & Reviewer instructions, M2.6 delivered a minimal functional D3 inbox (`M2Inbox.vue`, `m2/inbox.blade.php`) with zero design overhaul; Topu owns the final UI design pass locally.
4. **`laravel/ai` SDK Decision:** Rejected in M2.7 per primary-source spike (`laravel/ai v1.7.0` singleton worker BYOK key retention in `AiManager::$onDemandProviders`/`$instances` + `config/ai.php` collision); stateless thin `HttpGeminiAiGateway` sits behind `AiGatewayContract` for clean future swap if needed.
5. **Runtime Rate-Limit Store Under Load:** Cache-backed rate limiters use database/file cache in default config; verify Redis/cache backend sizing during staging/cutover planning (deferred to M3/operations).
