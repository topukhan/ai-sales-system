# Business Rules
- Merchant owns their data; product/catalog source is authority for price/stock.
- Availability (Topu, 2026-12-25): two source types normalized to one
  model — count-based synced from merchant site DB, or status-based manual
  (in_stock/low_stock/out_of_stock) for Messenger/semi-online sellers.
  Full inventory management is a non-goal. Order creation revalidates
  availability. See docs/architecture/AVAILABILITY.md.
- Pricing/COD (Topu + reviewer, 2026-12-25): delivery zones/charges,
  free-delivery threshold, COD on/off + fee and partial advance
  (bKash/Nagad, remainder COD) are merchant-configured, never hardcoded.
  One pricing service computes all amounts; order fields stay separate
  (subtotal/discount/delivery_charge/cod_fee/grand_total/advance_paid/
  due_amount/cod_collectible), snapshotted at customer confirmation and
  never recalculated after. Quote invalidates on any input/config change.
  AI communicates amounts only. See docs/architecture/PRICING_AND_COD.md.
- AI never invents product, price, stock, delivery charge or policy.
- Orders are created only by validated order tooling, never by AI text alone.
- Unknown information: say so and offer human handoff.
- Greeting/religious expressions only mirror the customer's own usage.
- OPEN: refunds/returns policy defaults, handoff SLA, data retention.
