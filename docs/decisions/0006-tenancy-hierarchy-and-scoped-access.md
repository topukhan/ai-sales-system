# ADR 0006 — Tenancy Hierarchy, Composite Isolation & Scoped Access

- **Date:** 2026-12-27 (Asia/Dhaka)
- **Status:** Proposed (M1 Phase B1 — awaiting Reviewer approval before B2)
- **Extends:** [ADR 0004 — Tenant isolation](0004-tenant-isolation.md) and [ADR 0005 — Scratch rebuild & M0 OS](0005-scratch-rebuild-and-m0-os.md)
- **Authority Inputs:** [INTENT.md](../../INTENT.md), [M1_PHASE_A_DESIGN.md](../architecture/M1_PHASE_A_DESIGN.md), [BUSINESS_RULES.md](../product/BUSINESS_RULES.md) (`P01–P08`, `D1–D3`)

## Context
The v1 `platform/` schema used a flat `Merchant` model without `Shop`, scoped team access, or tenant-safe queued job contracts. The rebuild locks `TENANT -> MULTIPLE SHOPS -> CHANNELS` (Website, Facebook Messenger, WhatsApp sharing one sales domain), locked `P08`/`D2` role tiers (`Owner`, `Admin`, `Staff` with `tenant` / `multi_shop` / `shop` assignment; full RBAC deferred), and fail-closed tenant isolation across HTTP, webhooks, database foreign keys, and queue workers.

## Decision

### 1. Tenant-Owned Schema Ownership & Composite `(id, tenant_id)` FKs (MySQL 8.x)
Shared MySQL 8.x schema. Every tenant-owned parent table defines `UNIQUE (id, tenant_id)` so child tables enforce composite `(parent_id, tenant_id)` foreign keys, making cross-tenant links impossible at the database layer. `users` is platform-global identity attached to tenants solely through `tenant_memberships`.

| Module (Single Owner) | Table | Tenant/Shop Scope | Required Composite FKs (`tenant_id`-bound) & Key Constraints |
|---|---|---|---|
| **Tenancy** | `tenants` | Root | PK `id` (tenant root) |
| **Tenancy** | `shops` | `tenant_id` | FK `(tenant_id) -> tenants(id)`; `UNIQUE (id, tenant_id)` |
| **Tenancy** | `tenant_memberships` | `tenant_id` | FK `(tenant_id) -> tenants(id)`, `(user_id) -> users(id)`; `UNIQUE (tenant_id, user_id)`, `UNIQUE (id, tenant_id)` |
| **Tenancy** | `membership_shop_scopes` | `tenant_id`, `shop_id` | FK `(membership_id, tenant_id) -> tenant_memberships(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)`; `UNIQUE (membership_id, shop_id)` |
| **Tenancy** | `shop_policies` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`; `UNIQUE (tenant_id, shop_id)` |
| **Tenancy** | `ai_provider_configs` | `tenant_id`, nullable `shop_id` | FK `(tenant_id) -> tenants(id)`, optional `(shop_id, tenant_id) -> shops(id, tenant_id)`; encrypted credentials (`$hidden`) |
| **Channels** | `channels` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`; `UNIQUE (id, tenant_id)`, `UNIQUE (type, external_identifier)` |
| **Channels** | `webhook_events` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`, optional `(channel_id, tenant_id) -> channels(id, tenant_id)`, optional `(product_source_id, tenant_id) -> product_sources(id, tenant_id)`; unique dedup key per channel/source |
| **Catalog** | `product_sources` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`; `UNIQUE (id, tenant_id)`; `authority_mode` (`internal\|external_api`) |
| **Catalog** | `products` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`, optional `(product_source_id, tenant_id) -> product_sources(id, tenant_id)`; `UNIQUE (id, tenant_id)` |
| **Catalog** | `product_variants` | `tenant_id`, `shop_id` | FK `(product_id, tenant_id) -> products(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)`; `UNIQUE (id, tenant_id)` |
| **Catalog** | `availability_records` | `tenant_id`, `shop_id` | FK `(product_id, tenant_id) -> products(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)`, optional `(product_variant_id, tenant_id) -> product_variants(id, tenant_id)` |
| **Customers** | `customers` | `tenant_id` | FK `(tenant_id) -> tenants(id)`; `UNIQUE (id, tenant_id)`; index `(tenant_id, normalized_phone)` (non-unique per P05) |
| **Customers** | `channel_identities` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`, `(channel_id, tenant_id) -> channels(id, tenant_id)`, nullable `(customer_id, tenant_id) -> customers(id, tenant_id)`; `UNIQUE (id, tenant_id)` |
| **Customers** | `identity_link_events` | `tenant_id` | FK `(channel_identity_id, tenant_id) -> channel_identities(id, tenant_id)`, `(customer_id, tenant_id) -> customers(id, tenant_id)` |
| **Customers** | `ad_attributions` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`, `(conversation_id, tenant_id) -> conversations(id, tenant_id)` |
| **Conversations** | `conversations` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`, `(channel_id, tenant_id) -> channels(id, tenant_id)`, `(channel_identity_id, tenant_id) -> channel_identities(id, tenant_id)`, nullable `(customer_id, tenant_id) -> customers(id, tenant_id)`, nullable `(tenant_id, assigned_user_id) -> tenant_memberships(tenant_id, user_id)`; `UNIQUE (id, tenant_id)` |
| **Conversations** | `conversation_slots` | `tenant_id`, `shop_id` | FK `(conversation_id, tenant_id) -> conversations(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)` |
| **Conversations** | `handoff_episodes` | `tenant_id`, `shop_id` | FK `(conversation_id, tenant_id) -> conversations(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)` |
| **Conversations** | `messages` | `tenant_id`, `shop_id` | FK `(conversation_id, tenant_id) -> conversations(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)`, nullable `(order_id, tenant_id) -> orders(id, tenant_id)`; unique dedup keys |
| **Orders** | `orders` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)`, `(conversation_id, tenant_id) -> conversations(id, tenant_id)`, nullable `(customer_id, tenant_id) -> customers(id, tenant_id)`; `UNIQUE (id, tenant_id)`; zero `DELETE` path (P07) |
| **Orders** | `order_items` | `tenant_id` | FK `(order_id, tenant_id) -> orders(id, tenant_id)` `ON DELETE RESTRICT`, `(product_id, tenant_id) -> products(id, tenant_id)` `ON DELETE RESTRICT`, optional `(product_variant_id, tenant_id) -> product_variants(id, tenant_id)` `ON DELETE RESTRICT` |
| **Orders** | `order_payment_submissions` | `tenant_id`, `shop_id` | FK `(order_id, tenant_id) -> orders(id, tenant_id)`, `(shop_id, tenant_id) -> shops(id, tenant_id)` |
| **Orders** | `delivery_zones` | `tenant_id`, `shop_id` | FK `(shop_id, tenant_id) -> shops(id, tenant_id)` |
| **Audit** | `audit_logs` | `tenant_id`, nullable `shop_id` | FK `(tenant_id) -> tenants(id)`, optional `(shop_id, tenant_id) -> shops(id, tenant_id)`; append-only, sanitized metadata (zero secrets) |

### 2. Fail-Closed `TenantContext` & `ShopContext` Resolution
No hidden global session magic and never trust client-supplied `tenant_id` or `shop_id` without verification:
1. **Dashboard HTTP:** Auth middleware resolves verified `tenant_memberships` for `(auth_user, active_tenant)` into immutable `TenantContext(tenant_id, membership_id, role, scope_type, allowed_shop_ids)`. Any route/query targeting a `shop_id` builds `ShopContext(tenant_id, shop_id)` only if `shop` belongs to `tenant_id` **and** is in `allowed_shop_ids`; otherwise fail-closed **`404`** (no existence leak).
2. **Website Widget Public HTTP:** Resolves active `channels(type=website, external_identifier=public_id)` + exact normalized `Origin` match -> binds server `TenantContext` + `ShopContext`. Invalid/disabled widget or origin -> `403`/`404` with zero writes.
3. **Inbound Webhooks (Messenger, WhatsApp, External API):** Verify raw-body HMAC (`hash_equals`) **before** JSON parsing (`403` on failure), then resolve `(tenant_id, shop_id)` strictly from verified `page_id` / `phone_number_id` / `product_source_id`. Payload `tenant_id`/`shop_id` is ignored; unknown/inactive source -> `200` drop + sanitized audit.

### 3. Explicit `Role × Scope × Action` Matrix (`D2`, `P08`)
Membership invariants: `Owner` always has `scope_type = tenant`. `Admin` always has `scope_type = tenant` (delegated management). `Staff` has `scope_type ∈ {tenant, multi_shop, shop}`; `multi_shop` requires ≥ 1 row in `membership_shop_scopes`, and `shop` enforces exactly 1 row.

| Action | `Owner` (`tenant`) | `Admin` (`tenant`) | `Staff` (`tenant`) | `Staff` (`multi_shop` / `shop`) |
|---|---|---|---|---|
| Transfer/delete tenant or modify `Owner` membership | `ALLOW` | `DENY (403)` | `DENY (403)` | `DENY (403)` |
| Manage `Admin`/`Staff` memberships & shop scopes | `ALLOW` | `ALLOW` (non-Owner only) | `DENY (403)` | `DENY (403)` |
| Create/update/archive `shops` | `ALLOW` | `ALLOW` | `DENY (403)` | `DENY (403)` |
| Manage `ai_provider_configs`, `channels` credentials, `product_sources` | `ALLOW` | `ALLOW` | `DENY (403)` | `DENY (403)` |
| Manage `shop_policies` (P01/P03), `delivery_zones`, pricing/COD/advance | `ALLOW` | `ALLOW` | `DENY (403)` | `DENY (403)` |
| Manage catalog (`products`, `INTERNAL` manual availability) | `ALLOW` | `ALLOW` | `DENY (403)` | `DENY (403)` |
| Read catalog & availability | `ALLOW` | `ALLOW` | `ALLOW` | `ALLOW` (assigned shops); `DENY (404)` other shops |
| Verify or reject payment proof (`P04`) | `ALLOW` | `ALLOW` | `DENY (403)` | `DENY (403)` |
| Inbox read, D3 handoff indicators, manual reply, `AI ↔ HUMAN` toggle, assign | `ALLOW` | `ALLOW` | `ALLOW` | `ALLOW` (assigned shops); `DENY (404)` other shops |
| Order read, confirm (when payment `NOT_REQUIRED`\|`VERIFIED`), cancel (`P07`) | `ALLOW` | `ALLOW` | `ALLOW` | `ALLOW` (assigned shops); `DENY (404)` other shops |
| `DELETE` any `Order` (`P07`) | `DENY (405)` | `DENY (405)` | `DENY (405)` | `DENY (405)` |
| Read `audit_logs` | `ALLOW` | `ALLOW` | `DENY (403)` | `DENY (403)` |
| Any cross-tenant resource ID | `DENY (404)` | `DENY (404)` | `DENY (404)` | `DENY (404)` |

### 4. Queue Worker Tenant-Context Contract
1. Every queued job implements `TenantAwareJob` carrying an immutable `JobTenantContext(tenant_id, shop_id, source, correlation_id)`. Dispatching without a valid context throws immediately.
2. `EnsureJobTenantContext` job middleware binds `TenantContext` + `ShopContext` before `handle()`, re-queries the target aggregate by `(id, tenant_id, shop_id)` to verify ownership (mismatch aborts with zero writes + `audit_logs(job.tenant_mismatch)`), and executes **`finally { TenantContext::clear(); ShopContext::clear(); }`** even on exceptions.
3. Outbound AI/channel sends resolve credentials strictly from the bound `(tenant_id, shop_id, channel_id)` — never fallback to another tenant's secret.

### 5. Required Negative & Cross-Tenant Test Cases (Mandatory in M2 CI on MySQL 8.x)
| ID | Scenario | Expected Result |
|---|---|---|
| `NT-01` | Unauthenticated request to any dashboard route | `401` |
| `NT-02` | Tenant A `Owner` reads/updates/cancels Tenant B `shop`, `product`, `channel`, `conversation`, `order`, or `payment_submission` | `404` (zero existence leak, zero mutation) |
| `NT-03` | Tenant A user sends forged `tenant_id` / `shop_id` in POST/PATCH body or webhook payload | Ignored or `404`/`403`; zero cross-tenant write |
| `NT-04` | `Staff(shop=S1)` accesses sibling shop `S2` (same tenant) inbox/order/catalog | `404` (no existence leak) |
| `NT-05` | `Staff(tenant\|multi_shop\|shop)` calls secret rotation, channel connect, `product_source`, `shop_policies`, pricing, or payment verification | `403` (zero mutation) |
| `NT-06` | `Admin` attempts to demote/remove `Owner` or delete/transfer tenant | `403` |
| `NT-07` | Long-lived worker runs Job A (Tenant 1, throws exception) then Job B (Tenant 2), plus mismatched `(order.tenant_id != job.tenant_id)` | Context cleared in `finally`; mismatched job aborts with zero write + audit |
| `NT-08` | Direct MySQL 8.x insert of `orders` / `conversations` / `membership_shop_scopes` pairing Tenant A `tenant_id` with Tenant B `shop_id` | MySQL FK constraint violation (`1452`) |

## Alternatives Considered
1. **Database-per-tenant:** Rejected — heavy migration/connection-pool overhead for small/semi-online merchants with no scale justification in v1.
2. **Eloquent global scopes alone (without composite FKs or explicit context):** Rejected — easily bypassed by raw queries, joins, or queued workers reusing container state.
3. **Full custom RBAC permission builder in M1/M2:** Rejected — explicitly deferred by locked `P08`/`D2`.

## Consequences
- **Positive:** Eliminates cross-tenant joins/FK corruption at the DB layer, removes all ambiguity in D2 Staff/Admin/Owner permissions, and prevents worker context bleed.
- **Trade-off:** Every tenant-scoped migration must include `tenant_id` + composite FK indexes and be tested on MySQL 8.x (SQLite alone is insufficient).

## Revisit Trigger
Revisit only if a future release introduces custom per-permission RBAC (`P08` post-v1), platform superadmin tenancy, or tenant-level database sharding.
