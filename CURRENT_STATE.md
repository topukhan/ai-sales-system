# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Nodes 2.1–2.6 APPROVED; Node 2.7 submitted**)
- **Current phase:** M2 Node **2.7 — AI Orchestration & Handoff** (provider-neutral `AiGatewayContract`, primary-source `laravel/ai` spike verdict -> stateless thin `HttpGeminiAiGateway` + deterministic `FakeAiGateway`, D1 authoritative `TenantContextAssembler`, server-bound `AiToolAllowlistValidator` + `AiToolExecutor`, `PostOutputPolicyGuard`, `SalesConversationOrchestrator` with `lockForUpdate` pre-send recheck & explicit `HUMAN` handoff, `P03` `HandoffTimeoutService` + `ProcessHandoffTimeoutJob`, monotonic `ShopPolicy.policy_version` + audit, MySQL 8.4 `CH-02`–`CH-06` & `PA-01`–`PA-10` tests) on `m2/node-2-7-ai-handoff`; **Node 2.8 paused until Reviewer approves 2.7**
- **Active branch:** `m2/node-2-7-ai-handoff` (branched from approved `m2/node-2-6-inbox` `e3852fb`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `e3852fb` on `m2/node-2-6-inbox` (`engineering-os` `52084872304`, `ci` `52084872346` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `No` (zero UI changes in M2.7, zero secrets, zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Nodes 2.1–2.6:** APPROVED (`b724f40`, `d5eac82`, `3c38477`, `29453c3`, `307a2d7`, `e3852fb`).
- **M2 Node 2.7 — AI Orchestration & Handoff (`m2/node-2-7-ai-handoff`):**
  - **`laravel/ai` B5 Spike Verdict:** Inspected `laravel/ai v1.7.0` (`bc7998f`) vs `laravel/framework v13.49.0` (PHP 8.3). While compatible and header-based for Gemini (`x-goog-api-key`), `Laravel\Ai\AiManager::build()` permanently retains every tenant's plaintext BYOK key in singleton worker memory (`$onDemandProviders` / `$instances`) without automatic per-job eviction, and `laravel/ai` owns `config/ai.php` colliding with v1 `platform/config/ai.php`. **Verdict:** Do not adopt `laravel/ai` in M2.7; implement stateless `HttpGeminiAiGateway` + deterministic `FakeAiGateway` behind Domain `AiGatewayContract`.
  - Added Domain `Ai` layer (`AiGatewayContract`, `AiCredentials` with redacted `__debugInfo()`, `AiGenerationRequest`, `AiGenerationResponse`, `AiGatewayUnavailableException`, `AiToolAllowlistValidator`, `PostOutputPolicyGuard`).
  - Added Infrastructure adapters (`HttpGeminiAiGateway` sending per-call BYOK key strictly via `x-goog-api-key` header with bounded timeout & fail-closed JSON validation; deterministic `FakeAiGateway`).
  - Added Application orchestration (`TenantContextAssembler` pulling D1 authoritative catalog via `AuthoritativeCatalogQueryService`, `AiToolExecutor` enforcing `P04` payment proof only & rejecting forbidden/cross-tenant tools, `SalesConversationOrchestrator` enforcing `P01`/`P02`, fail-closed catalog/AI outage handoff, `PostOutputPolicyGuard`, and `lockForUpdate` pre-send recheck aborting on in-flight `HUMAN`/close/merchant reply) + `P03` `HandoffTimeoutService` & `ProcessHandoffTimeoutJob` (`EnsureJobTenantContext`, single idempotent `handoff_apology:{conv}:{ep}`, zero `HUMAN -> AI` auto-reopen).
  - Upgraded `ShopAccessController::updatePolicy` (`PA-08`: monotonic `policy_version` + `audit_logs(policy.updated)`) and bound `AiGatewayContract` + `SalesConversationOrchestrator` in `AppServiceProvider`.
  - Authored MySQL 8.4 `AiOrchestrationSafetyTest.php` and `HandoffAndPreSendRecheckTest.php`.

## Active Work
- Completing M2.7 verification, pushing `m2/node-2-7-ai-handoff`, confirming green GitHub Actions CI (`engineering-os` & `ci` incl. `m2-mysql` + `platform`), and submitting M2.7 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.7)
- **M2.8:** Orders & Payments (`ADR 0009`: `bcmath` pricing/delivery/COD snapshots, `P04` Owner/Admin payment verify, `P05` phone identity + duplicate warning, `P07` cancel-only).
- **M2.9–M2.10:** Full tests/CI & M2 final review.

## Blockers
- **M2.8 paused on:** Reviewer approval of M2.7 (AI orchestration/handoff/spike verdict/MySQL 8.4 tests/CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (order creation/pricing/payment verification tools plug into `AiToolExecutor` in M2.8; `laravel/ai` remains a clean Infrastructure swap behind `AiGatewayContract` if future releases resolve per-job BYOK retention).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1–M2.6 approved; M2.7 AI orchestration & handoff on `m2/node-2-7-ai-handoff`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.7 local checks:** Pint `--test`, real MySQL 8.4 `AiOrchestrationSafetyTest` + `HandoffAndPreSendRecheckTest` (`5/5` tests), v1 `164/164` PHPUnit suite, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `32/32` M2 MySQL 8.4 CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1–M2.6 APPROVED; M2.7 awaits Reviewer approval before M2.8.

## Next Action
1. Confirm MySQL 8.4 M2.7 tests + v1 PHPUnit + Pint + validator pass, push `m2/node-2-7-ai-handoff`, and verify green GitHub Actions CI.
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.7 review.
