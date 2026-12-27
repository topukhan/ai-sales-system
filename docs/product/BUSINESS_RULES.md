# Business Rules

Authoritative summary aligned with [INTENT.md](../../INTENT.md), the **Locked M1 Policy Baseline (`P01–P08`)**, and **Locked Decisions (`D1–D3`, 2026-12-27)**. Do not invent missing policies.

## Locked Policy Baseline (`P01–P08`)
- **P01 (Refunds & returns):** Answer strictly from the merchant/shop configured refund policy; if unset, ambiguous, or customer requests a refund approval/exception, hand off to `HUMAN`. **AI never approves or promises a refund.**
- **P02 (Unknown info & AI/HUMAN handling):** Any unknown information transitions conversation handling to `HUMAN`. Admin/merchant explicitly controls switching between `AI` and `HUMAN`. **No AI reply is generated or sent while in `HUMAN` mode**, and async AI sends must recheck `handling_mode == AI` right before delivery.
- **P03 (Handoff timeout apology):** Handoff timeout duration is merchant-configurable in minutes. When no human replies within timeout, send **exactly one** idempotent apology message. **Never auto-return to `AI`.**
- **P04 (Payment verification & advance config):** **AI never verifies payment.** A customer-sent payment claim/screenshot/reference **≠ verified**. Orders stay `PENDING` until an authorized Owner/Admin explicitly confirms payment in the dashboard. Payment/advance configuration remains minimal.
- **P05 (Customer identity & duplicate phone):** Normalized phone number (primary) + conversation ID, strictly tenant-scoped. **Duplicate phone produces a non-blocking warning — never an order rejection and never silent auto-merging of unverified channel identities.**
- **P06 (External system authority & sync):** Merchant's external system is authoritative when integrated; otherwise our system is authoritative. External sync requires a **verified webhook / secure API**, **idempotency**, and **stale-event protection** (out-of-order older events never overwrite fresher data).
- **P07 (Order immutability):** **Orders are never deleted — cancel only.** Cancelled orders remain auditable and clear conversation order slots.
- **P08 (Scoped RBAC-ready):** Foundation is scoped RBAC-ready; full fine-grained custom RBAC builder is deferred.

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
- **Pricing, delivery & COD:** Delivery zones/charges, free-delivery threshold, COD on/off + fee, `ai_waive_limit`, and minimal advance-payment policies are merchant/shop-configured, never hardcoded. One pricing service computes all amounts; order fields stay separate (`subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `cod_collectible`), snapshotted at confirmation, and never recalculated afterward.
- **AI grounding & backend authority:** AI never invents products, prices, stock counts, delivery charges, discounts, or policies. Orders and post-order mutations occur only through validated backend domain services — never by AI text alone.
- **Customer identity & attribution separation:** Internal customer identity, channel identity, external platform IDs, conversations, and advertising attribution remain distinct.
- **Greeting & language neutrality:** Reply in the customer's language (Bangla, Banglish, English); greeting/religious expressions only mirror the customer's own usage.
- **State-transition safety:** All invalid conversation, order, payment, and sync state transitions are explicitly rejected.

## Open Business Decisions
None blocking M1 Phase A/B (`P01–P08` and `D1–D3` are all locked). Future post-first-release policies (full custom RBAC builder, notification center, data-anonymization engine, SaaS billing) remain explicitly deferred.
