# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M2 — Technical Foundation` (**Nodes 2.1–2.5 APPROVED; Node 2.6 submitted**)
- **Current phase:** M2 Node **2.6 — Minimal Inbox** (D3 minimal tenant/shop-scoped paginated list & basic filters, detail+cursor history, authorized shop-member assignment, strict `OPEN`/`HUMAN`/`CLOSED` status transitions, safe manual replies with `HUMAN`/`CLOSED` & 24h window pre-send recheck under `lockForUpdate`, `Role×Shop` on every endpoint, minimal functional `M2Inbox.vue` + `m2/inbox.blade.php` with zero design overhaul) on `m2/node-2-6-inbox`; **Node 2.7 paused until Reviewer approves 2.6**
- **Active branch:** `m2/node-2-6-inbox` (branched from approved `m2/node-2-5-webhooks` `307a2d7`; `main` untouched at `c5cfc0a`)
- **Last verified commit:** `307a2d7` on `m2/node-2-5-webhooks` (`engineering-os` `52083106617`, `ci` `52083106625` incl. `m2-mysql`); `main` at `c5cfc0a`; preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / Prod changes:** `Minimal functional M2 inbox view only (no v1 design overhaul; Topu owns final UI design locally)` | **Deployed:** `No` (`test-sales`/`sales` untouched)

## Completed Work
- **M0 (2026-12-26) & M1 (2026-12-27):** APPROVED & merged to `main` (`c5cfc0a`).
- **M2 Nodes 2.1–2.5:** APPROVED (`b724f40`, `d5eac82`, `3c38477`, `29453c3`, `307a2d7`).
- **M2 Node 2.6 — Minimal Inbox (`m2/node-2-6-inbox`):**
  - Added Domain enums/exception/contract in `platform/app/Domain/Conversations/`: `HandlingMode`, `InboxStatus`, `DomainTransitionException` (`422`), `OutboundReplySender`.
  - Added Application services in `platform/app/Application/Conversations/`: `SafeManualReplySender` (24h Meta/WhatsApp window guard -> `skipped_window_expired` + audit `CI-06`), `InboxQueryService` (D3 minimal scoped list, `unanswered_handoff_count`, `takeover_status`, `timeout_apology_status`, pagination, basic status/mode/assignee filters, detail + cursor history, authorized shop assignees), and `InboxActionService` (strict `lockForUpdate` assignment verifying authorized shop membership, ADR 0007 `OPEN`/`HUMAN`/`CLOSED` transition allowlist + `HandoffEpisode` lifecycle, safe manual reply requiring `HUMAN` & non-`CLOSED` with `client_message_id` idempotency, `first_human_reply_at`, and sanitized audits).
  - Added thin `InboxController` + 6 routes inside `ResolveShopContext` (`Gate::authorize(M2Action::ManageInbox)`) in `platform/routes/m2.php` and `OutboundReplySender` binding in `AppServiceProvider`.
  - Added minimal functional D3 UI (`platform/resources/views/m2/inbox.blade.php`, `platform/resources/js/components/M2Inbox.vue`, mounted in `platform/resources/js/app.js` without altering existing v1 pages).
  - Authored MySQL 8.4 `platform/tests/M2/MinimalInboxTest.php` (`CH-06`–`CH-10`, `CI-06`, `Role×Shop` & cross-tenant isolation).

## Active Work
- Completing M2.6 verification (`npm run build`, Pint, MySQL 8.4 `MinimalInboxTest`, v1 164-test suite, validator/evals), pushing `m2/node-2-6-inbox`, confirming green GitHub Actions CI, and submitting M2.6 on Notion `LATEST` (`TURN: Muse`).

## Pending Work (Paused Until Reviewer Approves M2.6)
- **M2.7:** AI + Handoff + Policy grounding (`ADR 0007`, `ADR 0008`).
- **M2.8–M2.10:** Orders/payments (`ADR 0009`), full tests/CI, M2 final review.

## Blockers
- **M2.7 paused on:** Reviewer approval of M2.6 (minimal inbox UI/controllers/policies/MySQL 8.4 tests/CI).

## Known Risks
See [docs/project/M2_IMPLEMENTATION_INVENTORY.md](docs/project/M2_IMPLEMENTATION_INVENTORY.md) §3 (live Graph/WhatsApp outbound transport plugs into `OutboundReplySender`, and AI orchestration plugs into `InboundAutomationDispatcher` in M2.7).

## Repository vs Runtime State
- **Repository state:** `main` at `c5cfc0a`; M2.1–M2.5 approved; M2.6 minimal inbox on `m2/node-2-6-inbox`; `archive/pre-rebuild-v1` intact at `711f55e`.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **M2.6 local checks:** `npm run build`, Pint `--test`, real MySQL 8.4 `MinimalInboxTest`, v1 `164/164` PHPUnit suite, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `27/27` M2 MySQL 8.4 CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** M2.1–M2.5 APPROVED; M2.6 awaits Reviewer approval before M2.7.

## Next Action
1. Confirm Vite build + MySQL 8.4 `MinimalInboxTest` + v1 PHPUnit + Pint + validator pass, push `m2/node-2-6-inbox`, and verify green GitHub Actions CI.
2. Overwrite Notion `LATEST` (`TURN: Muse`) + 1-line History for M2.6 review.
