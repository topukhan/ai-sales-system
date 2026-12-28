# Roadmap

All milestones follow strict phase gates (Master Prompt §20–§21). Do not start a milestone before the preceding milestone receives Reviewer + Topu approval.

- **M0 — Engineering Operating System First (done):** Repository reconnaissance, Git preservation tag (`archive/pre-rebuild-v1`), root constitution (`AGENTS.md`, `INTENT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`), 5 operational skills, 3-stage workflow, official Laravel 13 & Nuno Maduro research (Adopt/Reject/Defer), salvage inventory, upgraded validator + malformed-fixture tests, green CI, fresh-agent verification, independent Reviewer sign-off, Topu approval. *(No new app scaffold or UI changes.)*
- **M1 — Domain & Architecture Foundation (done):** Architecture and domain design only (no scaffolding). Resolve the 5 `OPEN` business policies with Topu; validate M0 stack/SDK research recommendations; define domain model (`Tenant -> Shop -> Channel`, `Customer`, `ChannelIdentity`, `AdAttribution`, `Catalog`, `ProductSource`, `Inventory`, `Conversation`, `Order`, `PaymentPolicy`, RBAC), architecture diagrams, ADRs, critical business flows, and golden behavioral test specifications.
- **M2 — Technical Foundation (built to `88ef574`, not merged; see gate report §0):** Finalize stack and package choices validated in M1 (e.g., Laravel 13, candidate AI SDK, Vue 3 + strict TypeScript); scaffold clean modular monolith; auth, RBAC, explicit tenant/shop context; MySQL 8.x schema; queued webhook/AI infrastructure; observability; Pest + `arch()` + Pint + Larastan + Vitest/ESLint/Prettier CI; migrate golden evals and retire legacy Python prototype (with Topu approval).
- **v2 plan (current, Reviewer-approved order 2026-12-28; replaces the rest of M2 and M3):** each node needs Reviewer approval before the next.
  - **R0** ADRs, amended rules, corrected claims, acceptance criteria (docs only)
  - **R1** Own database, neutral names, access fixes, full merchant setup
  - **R2** Reliable Messenger in and out (contracts reused by R3 and R6)
  - **R3** AI catalog answers, tools, provider registry, CSV import
  - **R4** Chat orders and payments
  - **R5** Website widget, on R4's order services
  - **R6** WhatsApp, on R2's messaging contracts
  - **R8** Release gate, full redesign of the merchant UI (no compromise on quality, Topu), cutover plan
  - *After the first release:* **R7** external catalog sync, sales-insight reports, second AI provider, automatic approval
- **M3+ — Incremental Product Implementation (historical, replaced by the v2 plan):** Deliver backend modules and screen-by-screen frontend workflows across all three mandatory first-release channels (Website embedded assistant, Facebook Messenger, WhatsApp) over one shared sales domain: merchant onboarding, tenant & shop management, catalog/sources/availability, customer identity, conversation state machine & provider-neutral AI layer, channel adapters, orders & pricing/COD, merchant dashboard, human handoff, attribution & operational visibility.
- **Deferred (Post-First-Release):** Platform superadmin, SaaS billing/subscriptions, hosted SaaS management, exact ERP warehouse accounting.
