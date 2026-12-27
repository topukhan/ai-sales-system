# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.6 (Minimal Inbox)

> **Status:** M2.1–M2.5 **APPROVED** (`307a2d7`); **M2.6 AUTHORIZED** (`tenant/shop-scoped list, detail+history, assignment to authorized staff, status OPEN/HUMAN/CLOSED, safe manual replies, Role×Shop on every op, HUMAN/CLOSED restrictions, pagination+basic filter, MySQL+auth tests. D3 minimal only, no cross-tenant visibility, no unauthorized assign/send, pre-send recheck, no CRM extras, preserve P01-P08/ADRs, no secrets. Note Topu owns final UI design locally — keep inbox UI minimal/functional, no design overhaul.`). **M2.7 NOT started.**

## 1. Objective
Implement the D3 Minimal Inbox backend (`InboxQueryService`, `InboxActionService`, `SafeManualReplySender`, `InboxController`) and a minimal functional Vue/Blade inbox view (`M2Inbox.vue`, `m2/inbox.blade.php`) enforcing `Role×Shop` authorization, cross-tenant isolation, authorized-member-only assignment, strict `OPEN`/`HUMAN`/`CLOSED` state transitions, and pre-send `lockForUpdate` manual reply guards.

## 2. Business Context
- Enforces `ADR 0006` (`D2` `Role×Shop` isolation), `ADR 0007` (`D3` minimal inbox — handoff indicator, unanswered count, takeover status, timeout/apology status only; `P02` `HUMAN`/`CLOSED` guards; `CH-06`–`CH-10`), and `CRITICAL_FLOWS.md` (`CI-06` 24h window guard).

## 3. Requirements (Reviewer M2.6 Checklist)
1. **D3 Minimal Scoped List, Pagination & Basic Filters (`CH-10`):** `InboxQueryService::listConversations` scopes strictly to `(tenant_id, shop_id)`, returns paginated conversations (`per_page` capped `1..50`) with basic filters (`status=open|human|closed|waiting_merchant|waiting_customer`, `handling_mode`, `assigned_user_id`), and surfaces ONLY D3 indicators (`unanswered_handoff_count`, `handling_mode`, `takeover_status`, `timeout_apology_status`) — zero CRM extras or notification center.
2. **Detail & History:** `InboxQueryService::getConversationDetail` enforces `(tenant_id, shop_id)` (`404` on mismatch), returns cursor-paginated chronological messages (`limit` + `before_id`), D3 status, and `authorized_assignees` restricted strictly to members authorized for that shop.
3. **Authorized-Staff-Only Assignment:** `InboxActionService::assign` validates under `lockForUpdate` that any non-null `assigned_user_id` holds a `TenantMembership` in the active tenant with `scope_type='tenant'` OR a `MembershipShopScope` covering `shop_id`; out-of-scope or cross-tenant assignees are rejected `422` (`conversation.transition_rejected`, zero mutation).
4. **Status `OPEN` / `HUMAN` / `CLOSED` & Safe Manual Replies (`CH-06`–`CH-08`, `CI-06`):** `InboxActionService::updateStatus` enforces ADR 0007 allowlist (`OPEN/AI -> HUMAN` creates `HandoffEpisode(timeout_at)`; `HUMAN -> OPEN/AI` resolves episode; `CLOSED` blocks direct `HUMAN`, double-close, and replies with `422`; authorized reopen `CLOSED -> OPEN`). `InboxActionService::sendManualReply` runs a pre-send `lockForUpdate` recheck requiring `inbox_status != closed` and `handling_mode == human`, deduplicates by `client_message_id`, enforces 24h Meta/WhatsApp window (`skipped_window_expired`), sets `first_human_reply_at`, and audits cleanly with zero secrets.
5. **Role×Shop Enforcement & Minimal Functional UI (`CH-09`):** Every endpoint in `InboxController` runs inside `ResolveTenantContext` + `ResolveShopContext` + `Gate::authorize(M2Action::ManageInbox)`. Minimal mobile-first `m2/inbox.blade.php` + `M2Inbox.vue` provides loading/empty/error/success states, filter, pagination, assignee select, status buttons, and reply composer without touching existing v1 dashboard UI.

## 4. Proposed Changes (`m2/node-2-6-inbox` from `307a2d7`)
- **Domain:** `platform/app/Domain/Conversations/{Enums/{HandlingMode,InboxStatus}.php,Exceptions/DomainTransitionException.php,Contracts/OutboundReplySender.php}`.
- **Application & Controller:** `platform/app/Application/Conversations/{InboxQueryService,InboxActionService,SafeManualReplySender}.php`, `platform/app/Http/Controllers/M2/InboxController.php`, `platform/app/Providers/AppServiceProvider.php`, `platform/routes/m2.php`.
- **Minimal Functional UI:** `platform/resources/views/m2/inbox.blade.php`, `platform/resources/js/components/M2Inbox.vue`, `platform/resources/js/app.js`.
- **MySQL 8.4 Tests:** `platform/tests/M2/MinimalInboxTest.php`.

## 5. Affected Modules
- `Conversations` (Domain/Application), `Http/Controllers/M2/InboxController`, `routes/m2.php`, `AppServiceProvider`, minimal M2 inbox Blade/Vue view (`resources/views/m2/`, `resources/js/components/M2Inbox.vue`, `resources/js/app.js`), `tests/M2/MinimalInboxTest.php`, and handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), M2.2–M2.5 schema/auth/catalog/webhook logic, v1 `Dashboard.vue`/`AuthForm.vue`, `tools/*`, legacy Python.

## 6. Architectural Implications
- Clean D3 inbox boundary ready for M2.7 (AI + Handoff + Policy Grounding & `P03` timeout scheduler) and Topu's local final UI styling pass.

## 7. Risks
- Live outbound Graph/WhatsApp HTTP send plugs into `OutboundReplySender` when real delivery transport is wired; M2.6 safely validates the 24h window and records `queued` / `sent` / `skipped_window_expired`.

## 8. Research References
- Implemented strictly from accepted `ADR 0006`, `ADR 0007` (`CH-06`–`CH-10`, `D3`), and `GOLDEN_TEST_SPECS.md` (`CI-06`).

## 9. Test Strategy
- Real MySQL 8.4 (`phpunit.m2.xml`): `MinimalInboxTest` (D3 scoped list, `unanswered_handoff_count`, pagination, status filters, detail/history cursor pagination, minimal UI render, authorized-member assignment + out-of-scope/cross-tenant `422`, `OPEN`/`HUMAN`/`CLOSED` allowlist, manual reply `HUMAN`/`CLOSED` `422`, `client_message_id` idempotency, 24h window `skipped_window_expired`, and `401`/`404` `Role×Shop` + cross-tenant isolation across every endpoint).
- Vite build (`npm run build`), legacy v1 `164/164` PHPUnit, Pint `--test`, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** Domain enums/exception/contract, `InboxQueryService`, `InboxActionService`, `SafeManualReplySender`, `InboxController`, `routes/m2.php`, `AppServiceProvider`, minimal `m2/inbox.blade.php` + `M2Inbox.vue`, and `MinimalInboxTest`.
- **Tests written:** `platform/tests/M2/MinimalInboxTest.php` (4 MySQL 8.4 integration tests covering D3 list/pagination/filters/history/UI, authorized assignment, status/reply/24h guards, and `Role×Shop` + cross-tenant isolation).
- **Tests executed & passed:** Vite `npm run build`, Pint `--test`, real MySQL 8.4 `MinimalInboxTest`, v1 `164/164` PHPUnit, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`; full `27/27` M2 MySQL 8.4 CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Browser screenshot pass on staging (deferred — Topu owns final UI design locally; minimal functional Blade/Vue entrypoint verified via HTTP test + Vite build); AI orchestration/timeout scheduler/orders (M2.7–M2.8).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.7).
- **UI changes / Deployed:** `Minimal functional M2 inbox view only (no design overhaul)` / `No`.

## 11. Open Questions
- None blocking M2.6.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.6 (minimal inbox UI/controllers/policies/MySQL 8.4 tests/green CI) and authorize **M2.7**.
