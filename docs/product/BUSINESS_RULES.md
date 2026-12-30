# Business Rules

Authoritative summary aligned with [INTENT.md](../../INTENT.md), the **Locked M1 Policy Baseline (`P01–P08`)**, and **Locked Decisions (`D1–D3`, 2026-12-27)**. Do not invent missing policies.

## Locked Policy Baseline (`P01–P08`)
- **P01 (Refunds & returns):** Answer strictly from the merchant/shop configured refund policy; if unset, ambiguous, or customer requests a refund approval/exception, hand off to `HUMAN`. **AI never approves or promises a refund.**
- **P02 (Unknown info & AI/HUMAN handling — amended by Topu 2026-12-28):** One unknown question goes to the merchant while the AI continues the rest of the conversation and never guesses the answer. The whole chat moves to `HUMAN` only for a refund or return beyond the written policy, a complaint, a request for a person, or merchant takeover. If the AI itself is unavailable, the chat waits for the merchant without being locked to `HUMAN`. Admin/merchant explicitly controls switching between `AI` and `HUMAN`. **No AI reply is generated or sent while in `HUMAN` mode**, and async AI sends must recheck `handling_mode == AI` right before delivery.
- **P03 (Handoff timeout apology):** Handoff timeout duration is merchant-configurable in minutes. When no human replies within timeout, send **exactly one** idempotent apology message. **Never auto-return to `AI`.**
- **P04 (Payment verification & advance config):** **AI never verifies payment.** A customer-sent payment claim/screenshot/reference **≠ verified**. Only an authorized Owner/Admin marks a payment verified, with the actual amount. *(Amended by Topu 2026-12-28:)* advance payment is set per shop as off, ask or required, plus a fixed amount, and **never blocks the order flow**: the order is created as `PENDING`, and an authorized member may approve it with the advance unpaid. That choice is recorded and the full amount stays due.
- **P05 (Customer identity & duplicate phone):** Normalized phone number (primary) + conversation ID, strictly tenant-scoped. **Duplicate phone produces a non-blocking warning — never an order rejection and never silent auto-merging of unverified channel identities.**
- **P06 (External system authority & sync):** Merchant's external system is authoritative when integrated; otherwise our system is authoritative. External sync requires a **verified webhook / secure API**, **idempotency**, and **stale-event protection** (out-of-order older events never overwrite fresher data).
- **P07 (Order immutability):** **Orders are never deleted — cancel only.** Cancelled orders remain auditable. (v2 has no conversation order slots; the draft of a chat takes their place.)
- **P08 (Scoped RBAC-ready):** Foundation is scoped RBAC-ready; full fine-grained custom RBAC builder is deferred.

## Owner Decisions of 2026-12-28 (v2)
- v2 starts with a new empty database. Nothing is brought from v1.
- Without a merchant AI key the AI is off and people handle the chats. A paid service where we supply the AI may come later; the design must allow it.
- The AI creates a pending order after the customer's yes. A person approves it. Automatic approval may come later, off by default.
- Any AI key a merchant adds is used, free or paid. We do not check or block it.
- CSV product import is in the first release. A second (backup) AI and external product sync come later.
- Avoid business-specific logic and keep it configurable. No flow may get stuck on one step. Tools must be useful without AI.

## Owner Decisions on Orders (2026-12-29, v2)
Full text: [R4_PLAN §8](../project/R4_PLAN.md).
- How to pay: the shop's payment accounts (method, type, number; more than one; optional note). The server writes the lines.
- An advance is information only; it never decides whether an order is created, and the AI never says an order is approved because of money.
- A product without a price is not ordered; the team is told and the other products go on.
- A total still unsent after Messenger's 24 hours may be told by phone by an Owner or Admin, written down, then approved. Never by the AI.
- A customer is told that an order was cancelled; a reason only if an admin writes it.
- Payment pictures: Owner and Admin only, kept as long as the order.
- No order without a chat for now; a member can create one from a chat at any time.
- No discount on a single order for now.
- *(2026-12-30)* The choices in the [R4 report](../project/R4_REPORT.md) are accepted; in website chats the customer must confirm before a total counts as seen.

## Locked M1 Decisions (`D1–D3`, 2026-12-27)
- **D1 (Merchant data ownership, authority & no M1 anonymization engine):** Merchant website/database is **merchant-owned**; our platform receives/fetches **exact data via secure API** with the external system authoritative. If a merchant has **no website/external system**, **our DB** is authoritative. **No anonymization engine in M1**; orders remain **cancel-only** (P07).
- **D2 (Scoped role tiers under P08):**
  - **Owner:** Full tenant authority (all shops, channels, secrets/BYOK keys, policies, pricing, payment verification, team management).
  - **Admin:** Delegated tenant/shop management and payment verification (no tenant-ownership deletion/transfer).
  - **Staff:** Strictly restricted to **assigned scope** (`tenant`, `multi-shop`, or single `shop`) for inbox, handoff takeover, and order operations (no secrets, channel credentials, or out-of-scope access). Full custom RBAC deferred.
- **D3 (First-release handoff visibility — no notification center):** Merchant inbox displays **handoff indicator + unanswered count + takeover status + timeout/apology status ONLY**. No notification center (email/push/webhook alert hub) in first release.

## Foundational Approved Rules
- **Merchant ownership:** Merchants own their business data, catalog, channels, AI keys, and customer relationships. Catalog/product source is the sole authority for product names, prices, and availability.
- **Availability & inventory separation:** Two source types normalized to one model — exact count/data synced from merchant's external system via secure API/webhook (D1/P06), or status-based manual (`in_stock`, `low_stock`, `out_of_stock`) in our DB when no website exists. Manual stock management is never represented as exact inventory accounting. Full ERP inventory management is a non-goal. Order creation revalidates availability.
- **Orders are not inventory:** An order is a commercial purchase agreement and does not silently reserve or deduct inventory.
- **Pricing, delivery & COD:** Delivery zones/charges, free-delivery threshold, COD on/off + fee, and minimal advance-payment policies are merchant/shop-configured, never hardcoded. One pricing service computes all amounts; order fields stay separate (`subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `cod_collectible`), snapshotted at confirmation, and never recalculated afterward. A charge or fee that nobody set is **not set**, never 0, and the total is then not set either. (`ai_waive_limit` exists only in v1; v2 has no waiving by the AI.)
- **AI grounding & backend authority:** AI never invents products, prices, stock counts, delivery charges, discounts, or policies. Orders and post-order mutations occur only through validated backend domain services — never by AI text alone.
- **Customer identity & attribution separation:** Internal customer identity, channel identity, external platform IDs, conversations, and advertising attribution remain distinct.
- **Greeting & language neutrality:** Reply in the customer's language (Bangla, Banglish, English); greeting/religious expressions only mirror the customer's own usage.
- **State-transition safety:** All invalid conversation, order, payment, and sync state transitions are explicitly rejected.

## Open Business Decisions
None blocking M1 Phase A/B (`P01–P08` and `D1–D3` are all locked). Future post-first-release policies (full custom RBAC builder, notification center, data-anonymization engine, SaaS billing) remain explicitly deferred.
