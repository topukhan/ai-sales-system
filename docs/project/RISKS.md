# Risk Register

| Priority | Risk | Owner | Mitigation |
|---|---|---|---|
| **P0** | Cross-tenant or cross-shop data leak (manual query filter omitted or queued job inherits prior tenant context) | Agent + Reviewer | Centralized explicit `TenantContext`, composite tenant FKs, mandatory tenant-aware job middleware, automated cross-tenant/cross-shop/job denial tests (M1/M2) |
| **P0** | Missing RBAC enforcement on merchant secrets and destructive actions | Agent + Reviewer | Explicit `owner`/`admin`/`staff` Policies on every endpoint before M3 features; verified authorization tests |
| **P1** | Synchronous webhooks & AI calls causing Meta timeouts or duplicate replies/orders | Agent | Mandatory queued idempotent webhook ingestion (`webhook_events` + dedup keys + retry/backoff) in M1/M2 |
| **P1** | Loss of verified v1 domain edge cases during scratch rebuild | Agent | Immutable tag `archive/pre-rebuild-v1` (verified via `git archive`) + `SALVAGE_INVENTORY.md` + M1 golden behavioral spec extraction |
| **P1** | AI invents product, price, stock count, discount, or mutates order directly | Agent | DB-authoritative state, server-side pricing/validation services, typed slots, golden & prompt-injection tests |
| **P1** | Governance drift or contradictory docs across multi-agent sessions | Agent + Reviewer | Single-truth root `INTENT.md` / `CURRENT_STATE.md` / `REVIEW_PACKET.md`, retired `PROJECT_STATE.md`, ADR 0005, validator + malformed-fixture CI tests |
| **P2** | Untrusted external skill scripts or unvetted dependencies | Agent + Topu | `skill-stewardship` audit gate + owner approval for executable scripts; `composer audit` & `npm audit` in CI |
| **P2** | Meta Messenger / WhatsApp API or policy changes | Agent research | Official Graph/Cloud API docs consulted at implementation time; thin replaceable HTTP channel adapters |
| **P2** | Operational info leakage in public repository scripts | Agent | Env-parameterized `tools/prod-cutover.sh`; zero hardcoded paths, usernames, DB names, domains, or secrets |
