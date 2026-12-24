# Contract 2 — Catalog (minimal core, source-defined rest)

Review decision (Topu, 2026-12-23): the first draft over-specified product
fields (variants, stock, tags, ...). That creates dependency on our format
and narrows the system. Catalog shape is source-specific — a site, an Excel
file, a Facebook catalog each have their own format, and the source provides
it. We do not dictate it.

## What the core actually needs (only this is fixed)
```json
{
  "id": "stable id from source",
  "name": "display name",
  "price": 850,
  "attributes": { "anything else the source provides, untouched": "..." }
}
```
- `id` + `name`: to identify and talk about the item.
- `price`: number when the source has one; absent/null when it does not.
  AI must never invent a price that is not here.
- `attributes`: everything else (description, stock, variants, images,
  sizes, ...) passes through in the source's own shape. Core may read
  attributes when present, must not require them.

## How a source connects
The catalog adapter reads the source in ITS format and maps only
id/name/price into the core shape above. Mapping lives in config
(see config.md `catalog.mapping`), so a new source = new mapping,
not new code and not a new contract.

## Rules
- Never invent product, price, or stock that the source did not provide.
- Unknown/absent stays absent — do not fill defaults that look like facts.
- Snapshot carries `shop_id` + `generated_at` so stale data is visible.
