# Pricing and COD Design

> **Historical (v1/M2).** In v2 an unknown charge is "not set" and there is no AI waiving. Current: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md).


Owner decision (Topu + reviewer agreed, 2026-12-25). Implemented
2026-12-25 (migration 000007, PricingController + zones, order amount
snapshot, dashboard Pricing section; AvailabilityPricingTest). Partial
advance collection/confirmation and quote invalidation remain future
work; advance_paid stays 0 until then. Delivery charge, COD and advance payment are merchant
business policy, so they are **merchant-configured**, never hardcoded and
never invented by AI. One pricing service is the authority for every
amount; AI only communicates amounts the service computed.

## Merchant configuration (per tenant)

- **Delivery zones** — merchant-defined list (name + charge). Zones are
  not hardcoded to Dhaka or any city; a merchant may have one flat zone
  or many (e.g. inside/outside city, per-district). Customer address/area
  resolves to a zone server-side; unresolved area → ask customer or human
  handoff, never guess a charge.
- **Free-delivery threshold** — optional subtotal at/above which delivery
  charge is 0. Merchant-set; absent means no free delivery.
- **COD on/off + COD fee** — merchant enables/disables cash on delivery
  and sets an optional COD fee (flat amount; 0 allowed). COD off means
  advance/full prepayment only, stated plainly to the customer.
- **Partial advance** — merchant may require an advance (e.g. delivery
  charge only, or a fixed amount/percentage) paid via bKash/Nagad before
  dispatch, with the remainder collected as COD. Advance amount/method is
  config, not AI discretion. Advance payment confirmation is a recorded
  event (merchant-verified or gateway callback later); AI never claims
  payment received on customer word alone.

## Order amount fields (separate, never one opaque total)

Every order stores each component separately so totals are auditable and
recomputable from parts:

- `subtotal` — catalog prices × quantities (server catalog authority;
  client/AI price never read, as already implemented)
- `discount` — merchant-approved discount only (0 default; AI cannot
  grant discounts beyond merchant config)
- `delivery_charge` — from the resolved zone, after free-threshold rule
- `cod_fee` — from merchant COD config (0 when COD off or fee unset)
- `grand_total` = subtotal − discount + delivery_charge + cod_fee
- `advance_paid` — confirmed advance received (0 until confirmed)
- `due_amount` = grand_total − advance_paid
- `cod_collectible` — amount the courier collects at delivery: due_amount
  when COD is on; 0 when fully prepaid or COD off

Currency is merchant-level config (BDT default for current merchants);
amounts are decimal, never float.

## Pricing service authority

- One server-side pricing service computes quotes and order amounts from
  catalog + merchant config + resolved zone. No other code path (AI,
  widget, channel adapter, client payload) computes or overrides amounts.
- **Quote invalidation:** a quote shown in conversation is tied to its
  inputs (items, quantities, zone, config version). Any change to items,
  address/zone, or merchant pricing config invalidates the quote; AI must
  re-quote from the service before customer confirmation. AI never
  carries a stale total forward.
- **Snapshot at confirmation:** when the customer explicitly confirms,
  all amount fields (and unit prices) are snapshotted onto the order.
  Later catalog/config changes never recalculate a confirmed order;
  merchant edits after confirmation are explicit order amendments with
  audit, not silent recomputation.
- AI communicates only: it may state service-computed amounts, explain
  delivery/COD/advance from merchant config, and collect address/payment
  intent. AI never invents a charge, waives a fee, promises free
  delivery, or confirms payment.
- Unknown zone, missing config, or ambiguous address: say so, ask, or
  offer human handoff. Never guess.
- Tenant-scoped like everything else; pricing config and orders are
  tenant-bound, cross-tenant access denied and tested when implemented.

## Implementation notes (when built)

- Tables: merchant pricing config + delivery zones (tenant-bound);
  amount fields added to orders; advance payment records with
  method/reference/status (pending/confirmed/rejected), merchant-confirmed
  first, gateway integration later behind the same contract.
- Merchant UI: zones CRUD, free threshold, COD toggle + fee, advance
  policy — validation, feedback, reload-safe (frontend-ui skill rules).
- Order flow: quote → customer confirmation snapshots amounts → advance
  (if required) confirmed → merchant confirm/dispatch → COD collectible
  shown in inbox/order detail.
- Tests: zone resolution + unknown zone, free-threshold boundary,
  COD off/fee, advance + remaining COD arithmetic, quote invalidation on
  item/zone/config change, confirmed-order snapshot immune to later
  price/config edits, forged client amounts ignored, cross-tenant denial.
