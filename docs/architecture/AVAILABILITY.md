# Availability Design

Owner decision (Topu, 2026-12-25). Implemented 2026-12-25 (migration
000007, product API + dashboard, order revalidation, AI grounding;
AvailabilityPricingTest). Count sync contract + stale-data handoff remain
future work; count is set via product API for now.
Full inventory management (warehouses, stock-in/out, purchase/supplier,
quantity ledger) remains an explicit non-goal. What the system needs is
**availability**: can the merchant accept an order for this product now?
AI must know it to respond and take orders correctly, and must never
invent it.

## Two source types, one internal model

Availability arrives differently per merchant type, but the sales domain
sees one normalized model. Channel/catalog adapters translate; domain and
AI never branch on source type.

1. **Count-based** — merchant has a website/database. The site syncs the
   exact ready-stock count per product into the system. Count is the
   merchant site's data; we store the synced value, we do not own stock.
2. **Status-based** — Messenger / semi-online sellers have no database to
   sync. The merchant manually sets a status per product:
   `in_stock` / `low_stock` / `out_of_stock`. No count exists and none is
   asked for.

## Normalized internal model (per tenant product)

- `availability_source`: `count` | `status`
- `availability_status`: `in_stock` | `low_stock` | `out_of_stock`
  (always present; derived for count-based, merchant-set for status-based)
- `stock_count`: integer, present only for count-based; null otherwise
- `is_active`: separate from availability — product in catalog at all vs
  currently orderable. A temporarily out-of-stock product is not deleted
  or disabled.
- `availability_updated_at`: when the source last reported; stale data is
  visible as stale, never silently trusted forever.

Count → status derivation (threshold merchant-configurable later, default
low-stock threshold small): count 0 → `out_of_stock`; count at/below
threshold → `low_stock`; above → `in_stock`.

## Rules

- Catalog/availability source is the authority. AI reads availability
  from it; AI never infers availability from conversation history,
  previous orders, or product descriptions, and never invents a count.
- AI wording follows the source: count-based may state the count only if
  merchant policy allows; status-based says in stock / low stock / out of
  stock, never a number.
- **Order creation revalidates availability** against the current source
  value, not the value the AI saw while chatting. Out-of-stock at order
  time → order is not created as confirmed; customer is told plainly and
  offered human handoff / merchant decision. Availability is
  merchant-declared (status-based) or site-synced (count-based), not
  quantity-verified by us — concurrent orders for the last item remain a
  merchant responsibility, stated in onboarding/docs.
- Unknown/stale availability: say so, offer human handoff. Never guess.
- Tenant-scoped like everything else; cross-tenant availability access is
  denied and tested when implemented.
- Variants: when variants exist, availability belongs to the sellable
  variant, not only the parent product. (Variant model itself is a later
  decision; do not assume product-level is sufficient forever.)

## Implementation notes (when built)

- Migration: availability fields on products (tenant-bound), default
  status-based `in_stock` for existing catalogs so nothing breaks.
- Merchant UI: status toggle per product (status-based); count shown
  read-only with last-sync time (count-based).
- Count sync contract: authenticated merchant-site push/pull, idempotent,
  tenant resolved server-side, never client-trusted tenant_id.
- Tests: derivation mapping, out-of-stock order rejection at creation,
  AI never states a count for status-based, stale/unknown handoff,
  cross-tenant denial.
- Future inventory service, if ever needed, plugs in behind this same
  availability contract without rewriting the order workflow.
