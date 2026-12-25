# Business Rules
- Merchant owns their data; product/catalog source is authority for price/stock.
- Availability (Topu, 2026-12-25): two source types normalized to one
  model — count-based synced from merchant site DB, or status-based manual
  (in_stock/low_stock/out_of_stock) for Messenger/semi-online sellers.
  Full inventory management is a non-goal. Order creation revalidates
  availability. See docs/architecture/AVAILABILITY.md.
- AI never invents product, price, stock, delivery charge or policy.
- Orders are created only by validated order tooling, never by AI text alone.
- Unknown information: say so and offer human handoff.
- Greeting/religious expressions only mirror the customer's own usage.
- OPEN: pricing, refunds/returns policy defaults, handoff SLA, data retention.
