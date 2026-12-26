---
name: business-analysis
description: Turn a business need into explicit actors, data ownership, workflows, business rules, exception paths, and checkable acceptance criteria before design or implementation.
---

# Business Analysis

Use this skill before architectural design or coding whenever requirements are new, ambiguous, or touch pricing, orders, inventory, tenancy, customer identity, channels, or handoff.

## Protocol
1. **Identify actors & data ownership:** Explicitly name every actor (Merchant Owner, Admin, Staff, End Customer, External Channel Platform, AI Assistant) and define who owns and may mutate each piece of data.
2. **Map the end-to-end flow:** Document happy path, validation failure path, duplicate/retry path, external outage path, and human-handoff path across all applicable channels (Website, Facebook Messenger, WhatsApp).
3. **Extract verified business rules:** Cross-check `INTENT.md`, `docs/product/BUSINESS_RULES.md`, and `docs/project/SALVAGE_INVENTORY.md`. Label each item clearly as:
   - `Approved rule` (explicitly confirmed by Topu)
   - `Salvaged v1 behavior` (implemented previously; confirm whether to keep or redesign)
   - `OPEN` (unresolved business policy)
4. **Separate business vs technical decisions:**
   - **Business decisions (Topu owns):** Pricing, COD/advance rules, refunds/returns, handoff SLAs, data retention, role scopes, feature priorities.
   - **Technical decisions (Agent/Reviewer own):** Data structures, package choices, queue mechanics, internal class layout.
5. **Surface unresolved requirements:** Record every missing business policy as `OPEN` in `INTENT.md` and `docs/product/BUSINESS_RULES.md`. Present Topu with: (1) Issue, (2) Why it matters, (3) Recommendation, (4) Alternatives, (5) Whether approval is required. Never silently invent a business policy.
6. **Define testable acceptance criteria:** Write checkable behavioral facts and invariants (e.g., server-computed totals, cross-tenant denial, duplicate-webhook idempotency) — never brittle exact AI phrasing.
