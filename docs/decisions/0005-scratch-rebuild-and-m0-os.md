# ADR 0005 — Scratch Rebuild Governance & M0 Engineering OS Upgrade

- **Date:** 2026-12-26 (Asia/Dhaka)
- **Status:** Accepted (Topu & Reviewer approved 2026-12-26)
- **Supersedes:** [ADR 0002 — Git history](0002-git-history.md) (history restart allowance); updates [ADR 0001 — Engineering OS](0001-engineering-os.md) and [ADR 0003 — M1 architecture](0003-m1-architecture.md) scope for the scratch rebuild.

## Context
The v1 Laravel + Vue implementation under `platform/` validated key product behaviors (164 PHPUnit tests, working Messenger webhook/token validation, pricing/COD snapshots, order-linked inbox, trilingual state machine) but accumulated structural debt:
- `SalesConversationService.php` grew to 1,263 lines; `Inbox.vue` grew to 1,054 lines; `Dashboard.vue` grew to 748 lines.
- `GeminiProvider` mixes prompts, catalog querying, and transport.
- Flat `Merchant` tenancy lacks `Shop`, `Customer`, `ChannelIdentity`, `AdAttribution`, `WhatsApp`, and queued webhook/AI jobs.
- Website and Messenger conversation pipelines diverged.
- Existing M0 governance had ultra-terse skills (11–23 lines), an append-only contradictory `PROJECT_STATE.md`, no `INTENT.md` or `REVIEW_PACKET.md`, and no negative-fixture validator test.

There are no real production users or customer data, and Topu approved a **scratch rebuild** starting with an upgraded **M0 Engineering Operating System**.

## Decision
1. **Preserve full Git history (supersedes ADR 0002):** Never force-push or rewrite Git history. Lock the pre-rebuild baseline (`711f55e`) under annotated tag `archive/pre-rebuild-v1` and verify restorability before any future cleanup.
2. **M0 Engineering OS First:** Complete governance, root constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`), 5 operational core skills, 3-stage review pipeline, official Laravel 13 + Nuno Maduro ecosystem research, validator + negative-fixture tests, and green CI **before** M1 domain design or M2 application scaffolding.
3. **Single source of truth for execution state:** Adopt root `CURRENT_STATE.md` and retire `docs/project/PROJECT_STATE.md` to eliminate duplicate/contradictory state records.
4. **Locked rebuild architecture (carried into M1/M2):** Modular monolith; `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Messenger, WhatsApp sharing one domain); explicit server-side tenant isolation; queued idempotent webhooks; provider-neutral AI layer; separated catalog/inventory/sources, customer/channel identities, ad attribution, and orders.
5. **Salvage, do not blindly destroy or copy:** Retain `platform/` and legacy Python as read-only salvage sources during M0/M1; extract behavioral specs before replacing them in M2+.
6. **Operational hygiene:** Sanitize `tools/prod-cutover.sh` to env-based configuration (no hardcoded server paths, usernames, DB names, or domains) and fix `.github/workflows/ci.yml` Vite-before-test ordering.

## Alternatives Considered
- **Incremental refactor of `platform/` in place:** Rejected because retrofitting `Shop`, `Customer`, `ChannelIdentity`, explicit tenant context, queued webhooks, and typed AI state onto a 1,263-line service and flat schema carries higher regression risk than a governed rebuild backed by extracted behavioral specs.
- **Starting an orphan Git repository without history:** Rejected by Topu & Reviewer; preserving history + `archive/pre-rebuild-v1` provides zero-cost traceability and verifiable recovery.

## Consequences
- No new product features or UI changes occur during M0 (`UI changes: No`).
- Multi-agent sessions gain unambiguous authority hierarchy, enforceable validator checks, and reproducible review packets.
- Existing `platform/` tests remain runnable and green in CI during M0/M1 as reference specifications.

## Revisit Trigger
Revisit after M0 Reviewer & Topu sign-off (before M1 domain model approval) and again at M2 when retiring `platform/` v1 and legacy Python directories.
