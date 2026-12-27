# Business Rules

Authoritative summary aligned with [INTENT.md](../../INTENT.md) and the **Locked M1 Policy Baseline (`P01–P08`, 2026-12-27)**. Do not invent missing policies.

## Locked Policy Baseline (`P01–P08`)
- **P01 (Refunds & returns):** Answer strictly from the merchant/shop configured refund policy; if unset, ambiguous, or customer requests a refund approval/exception, hand off to `HUMAN`. **AI never approves or promises a refund.**
- **P02 (Unknown info & AI/HUMAN handling):** Any unknown information transitions conversation handling to `HUMAN`. Admin/merchant explicitly controls switching between `AI` and `HUMAN`. **No AI reply is generated or sent while in `HUMAN` mode.**
- **P03 (Handoff timeout apology):** Handoff timeout duration is merchant-configurable in minutes. When no human replies within timeout, send **exactly one** idempotent apology message. **Never auto-return to `AI`.**
- **P04 (Payment verification & advance config):** **AI never verifies payment.** A customer-sent payment screenshot or reference **≠ verified**. Orders stay `PENDING` until an admin explicitly confirms payment in the dashboard. Payment/advance configuration remains minimal.
- **P05 (Customer identity & duplicate phone):** Normalized phone number (primary) + conversation ID, strictly tenant-scoped. **Duplicate phone produces a non-blocking warning — never an order rejection and never silent auto-merging of unverified channel identities.**
- **P06 (External system authority & sync):** Merchant's external system is authoritative when integrated; otherwise our system is authoritative. External sync requires a **verified webhook**, **idempotency**, and **stale-event protection** (out-of-order older events ignored & audited).
- **P07 (Order immutability):** **Orders are never deleted — cancel only.** Cancelled orders remain auditable and clear conversation order slots.
- **P08 (Scoped RBAC-ready):** Foundation is scoped RBAC-ready (tenant + optional shop scope seam + Policy enforcement); full fine-grained custom RBAC builder is deferred.

## Foundational Approved Rules
- **Merchant ownership:** Merchants own their business data, catalog, channels, AI keys, and customer relationships. Catalog/product source is the sole authority for product names, prices, and availability.
- **Availability & inventory separation:** Two source types normalized to one model — count-based synced from an external source (P06), or status-based manual (`in_stock`, `low_stock`, `out_of_stock`). Manual stock management is never represented as exact inventory accounting. Full ERP inventory management is a non-goal. Order creation revalidates availability. See [AVAILABILITY.md](../architecture/AVAILABILITY.md).
- **Orders are not inventory:** An order is a commercial purchase agreement and does not silently reserve or deduct inventory.
- **Pricing, delivery & COD:** Delivery zones/charges, free-delivery threshold, COD on/off + fee, `ai_waive_limit`, and advance-payment policies are merchant/shop-configured, never hardcoded. One pricing service computes all amounts; order fields stay separate (`subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`, `cod_collectible`), snapshotted at confirmation, and never recalculated afterward. See [PRICING_AND_COD.md](../architecture/PRICING_AND_COD.md).
- **AI grounding & backend authority:** AI never invents products, prices, stock counts, delivery charges, discounts, or policies. Orders and post-order mutations occur only through validated backend domain services — never by AI text alone.
- **Customer identity & attribution separation:** Internal customer identity, channel identity, external platform IDs, conversations, and advertising attribution remain distinct.
- **Greeting & language neutrality:** Reply in the customer's language (Bangla, Banglish, English); greeting/religious expressions only mirror the customer's own usage.

## Remaining Open Business Decisions (For Topu Approval Before M1 Phase B)
See [M1_PHASE_A_DESIGN.md](../architecture/M1_PHASE_A_DESIGN.md) §6 for full options & recommendations:
1. **D1 — Data retention & customer/Meta data-deletion vs P07 (order never delete):** Confirm PII anonymization/redaction on verified deletion requests while retaining immutable non-PII order/audit records.
2. **D2 — Minimal role capability split under P08:** Confirm `owner`/`admin` (secrets, channels, policies, payment confirmation) vs `staff` (inbox, handoff, order status) boundary.
3. **D3 — First-release merchant handoff alert channel:** Confirm dashboard inbox badge/queue filter only in first release (email/push/webhook deferred).
