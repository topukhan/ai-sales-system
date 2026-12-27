# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.7 (AI Orchestration & Handoff)

> **Status:** M2.1–M2.6 **APPROVED** (`e3852fb`); **M2.7 AUTHORIZED** (`orchestration via approved adapters, D1 authoritative data, tenant-isolated context assembly, safe generation, explicit HUMAN handoff/ownership, no AI send while HUMAN/CLOSED, pre-send rechecks, timeout/error/unavailable-data safe handling, AI never invents price/stock/order/payment, safety/isolation/handoff tests. No auto-reopen HUMAN, fail closed, no secrets/customer data in logs, preserve P01-P08/ADRs. Include laravel/ai spike verdict behind AiGatewayContract per B5; adopt only if clean, else thin Http adapter — report evidence.`). **M2.8 NOT started.**

## 1. Objective
Deliver provider-neutral AI orchestration and `P01`–`P04` handoff safeguards behind `AiGatewayContract`, execute & document the `laravel/ai` spike verdict, assemble strictly tenant/shop-isolated D1 catalog + versioned policy context, enforce tool allowlists & post-output guards, run `lockForUpdate` pre-send rechecks, and enforce `P03` single idempotent timeout apologies with zero `HUMAN -> AI` auto-reopen.

## 2. Business Context & `laravel/ai` B5 Spike Verdict
- **Spike Evidence (`laravel/ai v1.7.0`, commit `bc7998f`, against `laravel/framework v13.49.0`, PHP `8.3`):**
  1. Compatible with Laravel 13 / PHP 8.3, sends Gemini key via `x-goog-api-key` header (`CreatesGeminiClient.php`), and includes `illuminate/json-schema` structured output + `InteractsWithFakeAgents`.
  2. **Blocker 1 (Multi-tenant BYOK retention in worker memory):** `Laravel\Ai\AiManager::build($config)` stores plaintext per-tenant BYOK keys in the singleton `$this->onDemandProviders[$name]` and `$this->instances[$name]` arrays indefinitely with zero automatic per-job eviction across queued tenant jobs.
  3. **Blocker 2 (Config collision & bloat):** `laravel/ai` claims `config/ai.php` (`ai.default`, `ai.providers.*`), colliding with v1 `platform/config/ai.php` (`ai.provider`, `ai.gemini.*`) tested by the 164 v1 PHPUnit tests during M2 coexistence.
- **Verdict:** **Do NOT adopt `laravel/ai` in M2.7.** Implement stateless thin `HttpGeminiAiGateway` + deterministic `FakeAiGateway` behind Domain `AiGatewayContract` (`ADR 0008`). Per-tenant BYOK keys are sent per-invocation in `x-goog-api-key` header only, never cached in singleton worker arrays, never placed in URLs, and redacted in `AiCredentials::__debugInfo()`.

## 3. Requirements (Reviewer M2.7 Checklist)
1. **Approved adapter abstraction (`AiGatewayContract`):** Zero vendor SDK types in Domain; `HttpGeminiAiGateway` (stateless header-only BYOK, 8s timeout, strict JSON parsing, fail-closed `AiGatewayUnavailableException`) and deterministic `FakeAiGateway` bound in `AppServiceProvider`.
2. **D1 authoritative & tenant-isolated context (`TenantContextAssembler`, `PA-10`):** Scoped strictly to `(tenant_id, shop_id)`, pulls live/authoritative catalog via M2.4 `AuthoritativeCatalogQueryService` (external API outage fails closed to `HUMAN` with 0 invented price/stock), loads versioned `ShopPolicy`, and keeps `AiCredentials` out of prompt payloads.
3. **Policy grounding, tool allowlist & post-output guard (`P01`, `P04`, `PA-01`–`PA-09`):** Missing refund policy or refund-approval asks hand off to `HUMAN` before LLM call; `AiToolAllowlistValidator` + `AiToolExecutor` block forbidden tools (`verifyPayment`, `approveRefund`, etc.), forged args (`tenant_id`, `price`, `discount`), and cross-tenant products (`ai.tool_denied`), while `submitPaymentProof` creates `SUBMITTED` records only (`Order.status` & `advance_paid` untouched); `PostOutputPolicyGuard` blocks unbacked refund/discount/payment-verified replies (`ai.output_rejected_guard`); `ShopAccessController::updatePolicy` increments `policy_version` monotonically + audits `policy.updated`.
4. **No AI send while `HUMAN`/`CLOSED` & pre-send rechecks (`P02`, `CH-02`, `CH-03`):** Pre-generation check blocks `HUMAN`/`CLOSED` (0 AI calls); after external LLM call (run outside DB lock), `SalesConversationOrchestrator` acquires `DB::transaction` + `lockForUpdate` and aborts send if `handling_mode !== 'ai'`, `inbox_status === 'closed'`, or a merchant replied in flight (`ai.reply_aborted_human_takeover` / `ai.reply_aborted_closed`).
5. **`P03` timeout apology & zero auto-reopen (`CH-04`–`CH-06`):** `HandoffTimeoutService` + `ProcessHandoffTimeoutJob` (`TenantAwareJob` + `EnsureJobTenantContext` `finally` clear) sends at most ONE idempotent apology (`handoff_apology:{conv}:{ep}`), respects `first_human_reply_at` and 24h window guard, and **NEVER** switches `HUMAN -> AI`.

## 4. Proposed Changes (`m2/node-2-7-ai-handoff` from `e3852fb`)
- **Domain (`platform/app/Domain/Ai/`):** `Contracts/AiGatewayContract.php`, `DTOs/{AiCredentials,AiGenerationRequest,AiGenerationResponse}.php`, `Exceptions/AiGatewayUnavailableException.php`, `Services/{AiToolAllowlistValidator,PostOutputPolicyGuard}.php`.
- **Infrastructure (`platform/app/Infrastructure/Ai/`):** `HttpGeminiAiGateway.php`, `FakeAiGateway.php`.
- **Application & Providers:** `platform/app/Application/Ai/{TenantContextAssembler,AiToolExecutor,SalesConversationOrchestrator}.php`, `platform/app/Application/Conversations/{HandoffTimeoutService.php,Jobs/ProcessHandoffTimeoutJob.php}`, `platform/app/Http/Controllers/M2/ShopAccessController.php` (`updatePolicy` versioning/audit), `platform/app/Providers/AppServiceProvider.php`.
- **MySQL 8.4 Tests:** `platform/tests/M2/{AiOrchestrationSafetyTest,HandoffAndPreSendRecheckTest}.php`.

## 5. Affected Modules
- `Ai` (Domain/Application/Infrastructure), `Conversations` (`HandoffTimeoutService`, `ProcessHandoffTimeoutJob`), `ShopAccessController::updatePolicy`, `AppServiceProvider`, `tests/M2/*`, and handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), M2.2–M2.6 migrations/auth/catalog/webhooks/inbox, v1 code/views, `tools/*`, legacy Python.

## 6. Architectural Implications
- Completes the end-to-end safe AI orchestration + handoff pipeline (`M2.5 webhook -> M2.7 SalesConversationOrchestrator -> M2.4 D1 Catalog -> M2.6 D3 Inbox`) ready for M2.8 Orders & Payments.

## 7. Risks
- Order proposal & `bcmath` delivery/COD calculation tools are wired in M2.8; in M2.7 `AiToolExecutor` strictly enforces allowlist validation and `P04` payment submission only without inventing orders/totals.

## 8. Research References
- Implemented strictly from accepted `ADR 0006`, `ADR 0007` (`CH-01`–`CH-06`), `ADR 0008` (`PA-01`–`PA-10`), `CRITICAL_FLOWS.md` §3 (`laravel/ai` spike gate), and primary-source inspection of `laravel/ai v1.7.0`.

## 9. Test Strategy
- Real MySQL 8.4 (`phpunit.m2.xml`): `AiOrchestrationSafetyTest` (`PA-01`–`PA-10`, D1 catalog outage fail-closed, `HttpGeminiAiGateway` header-only BYOK & timeout fail-closed, zero secrets/customer text in audit logs) + `HandoffAndPreSendRecheckTest` (`CH-02`–`CH-06`, in-flight takeover & close race abort, `P03` single idempotent apology via `ProcessHandoffTimeoutJob` + `EnsureJobTenantContext` `finally` reset, zero `HUMAN -> AI` auto-reopen).
- Legacy v1 regression (`phpunit.xml`): all 164 v1 PHPUnit tests pass.
- Style & governance: Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** `Domain/Ai`, `Infrastructure/Ai`, `Application/Ai`, `HandoffTimeoutService`, `ProcessHandoffTimeoutJob`, `ShopAccessController::updatePolicy` versioning/audit, `AppServiceProvider` bindings, and MySQL 8.4 tests.
- **Tests written:** `AiOrchestrationSafetyTest.php` (3 tests) + `HandoffAndPreSendRecheckTest.php` (2 tests) covering `PA-01`–`PA-10` & `CH-02`–`CH-06`.
- **Tests executed & passed:** Pint `--test`, real MySQL 8.4 M2.7 tests, v1 `164/164` PHPUnit, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `32/32` M2 MySQL 8.4 CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Live external Gemini network call (verified via `Http::fake` header/timeout/JSON assertions without real API keys); Orders & Payments flow (deferred to M2.8).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.8).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.7.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.7 (AI orchestration, handoff, `laravel/ai` spike verdict, MySQL 8.4 tests, green CI) and authorize **M2.8**.
