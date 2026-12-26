# Business Rules

Authoritative summary aligned with [INTENT.md](../../INTENT.md). Do not invent missing policies.

## Approved Rules
- **Merchant ownership:** Merchants own their business data, catalog, channels, AI keys, and customer relationships. Catalog/product source is the sole authority for product names, prices, and availability.
- **Availability & inventory separation:** Two source types normalized to one model — count-based synced from an external source, or status-based manual (`in_stock`, `low_stock`, `out_of_stock`). Manual stock management is never represented as exact inventory accounting. Full ERP inventory management is a non-goal. Order creation revalidates availability. See [AVAILABILITY.md](../architecture/AVAILABILITY.md).
- **Orders are not inventory:** An order is a commercial purchase agreement and does not silently reserve or deduct inventory.
- **Pricing, delivery & COD:** Delivery zones/charges, free-delivery threshold, COD on/off + fee, `ai_waive_limit`, and advance-payment policies (full advance / partial advance such as bKash/Nagad + remainder COD) are merchant/shop-configured, never hardcoded. One pricing service computes all amounts; order fields stay separate (`subtotal`, `discount`, `delivery_charge`, `cod_fee`, `grand_total`, `advance_paid`, `due_amount`), snapshotted at confirmation, and never recalculated afterward. See [PRICING_AND_COD.md](../architecture/PRICING_AND_COD.md).
- **AI grounding & backend authority:** AI never invents products, prices, stock counts, delivery charges, discounts, or policies. Orders and post-order mutations (cancel, negotiate/waive, modify) occur only through validated backend domain services — never by AI text alone.
- **Customer identity separation:** Internal customer identity, channel identity, external platform IDs (PSID, WhatsApp phone, website visitor ID), and conversations remain distinct. Never auto-merge customers on weak identifiers; identity linking requires verified evidence and explicit rules.
- **Advertising attribution separation:** Campaign, ad, referral, and tracking attribution are modeled separately from customer identity and order business rules.
- **Human handoff & unknown info:** When information is unknown or the customer requests a human, say so clearly and hand off to merchant handling (pausing AI replies while preserving full conversation context).
- **Greeting & language neutrality:** Reply in the customer's language (Bangla, Banglish, English); greeting/religious expressions only mirror the customer's own usage.

## Open Business Rules (Deferred to M1 — Topu Approval Required)
1. Refunds / returns policy defaults and post-confirmation cancellation policy.
2. Human handoff SLA and merchant notification channels.
3. Partial advance payment verification flow (manual proof vs payment link).
4. Data retention and automated Meta/customer data-deletion execution policy.
5. Multi-shop team role scope (tenant-wide vs shop-scoped staff access).
