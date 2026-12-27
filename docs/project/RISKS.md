# Risk Register

Authoritative risk register aligned with M1 Phase A (`P01–P08`, `D1–D3`) and [M1_PHASE_A_DESIGN.md](../architecture/M1_PHASE_A_DESIGN.md).

| Priority | Risk | Owner | Concrete Safeguard / Mitigation |
|---|---|---|---|
| **P0** | Cross-tenant or out-of-scope shop leak (HTTP, webhooks, or queued jobs inheriting prior tenant context) | Agent + Reviewer | Fail-closed `TenantContext`/`ShopContext`, composite `(id, tenant_id)` FKs, D2 scoped Policies (`Owner` full tenant / `Admin` delegated / `Staff` assigned scope; cross-tenant & out-of-scope return `404`), mandatory worker context re-validation + `finally` reset |
| **P0** | AI approves/promises refund (P01), replies in `HUMAN` mode (P02), or verifies payment claim/screenshot (P04) | Agent + Reviewer | Zero AI refund/payment-confirm tools; `HUMAN` blocks AI generation + **pre-send lock recheck** aborts in-flight async AI replies if takeover/close occurred; payment claim creates `SUBMITTED` only, order stays `PENDING` until Owner/Admin confirms |
| **P0** | Unverified, forged, or replayed webhook mutates conversations, orders, or merchant stock | Agent + Reviewer | Raw-body HMAC `hash_equals` verification **before** JSON parsing (`403` on failure), server-only tenant/shop mapping (`page_id`/`phone_number_id`/`product_source_id`), DB unique dedup keys, rate limits, payload size caps |
| **P1** | Handoff timeout race sends duplicate apologies or auto-returns conversation to `AI` (P03) | Agent | `lockForUpdate` on `HandoffEpisode`, unique message key `handoff_apology:{conv}:{ep}`, skip if human already replied, zero code path auto-returns `HUMAN -> AI` |
| **P1** | Out-of-order external catalog/stock sync webhook overwrites newer merchant data (D1/P06) | Agent | External merchant system authoritative when integrated (exact data via secure API); `lockForUpdate` + monotonic `source_version`/`occurred_at` guard rejects stale events (`sync.stale_ignored`, zero overwrite) |
| **P1** | Invalid state transition corrupts order, payment, or conversation lifecycle (P04/P07) | Agent | Explicit allowlist transition matrices enforced inside `DB::transaction` + `lockForUpdate`; invalid transitions explicitly rejected (`422`); zero `DELETE` path on orders (cancel only) |
| **P1** | Duplicate phone silently auto-merges customers or rejects valid orders (P05) | Agent | Tenant-scoped `normalized_phone` primary lookup emits non-blocking `duplicate_phone_warning` only; unverified channel identities never auto-merged |
| **P1** | Website, Messenger, and WhatsApp diverge in sales, pricing, or handoff behavior | Agent + Reviewer | All 3 thin channel adapters route through one shared `SalesConversationOrchestrator` & `OrderService`; zero sales rules in adapters |
| **P1** | Loss of verified v1 domain edge cases during scratch rebuild | Agent | Immutable tag `archive/pre-rebuild-v1` (`711f55e`, `git archive` verified) + `SALVAGE_INVENTORY.md` + M1 Phase B4 `GOLDEN_TEST_SPECS.md` |
| **P2** | Untrusted external skill scripts or unvetted dependencies | Agent + Topu | `skill-stewardship` audit gate + Topu approval for executable scripts; `composer audit` & `npm audit` in CI |
| **P2** | Operational info leakage or accidental execution of `tools/prod-cutover.sh` | Agent + Topu | Env-parameterized with strict allowlists, `--dry-run` default, `CONFIRM_PROD_CUTOVER=YES` + TTY confirmation, DO-NOT-EXECUTE-IN-M0/M1 guard |
| **P2** | Meta Messenger / WhatsApp API or policy changes | Agent research | Official Graph/Cloud API docs verified at M2/M3 build time; thin replaceable internal HTTP adapters |
