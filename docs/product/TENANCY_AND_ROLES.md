# Tenancy, Shops & Roles

- **Locked hierarchy ([INTENT.md](../../INTENT.md)):** `TENANT -> MULTIPLE SHOPS -> CHANNELS`.
  - A **Tenant** represents a merchant organization.
  - A Tenant may own **multiple Shops** (never assume 1 tenant = 1 shop).
  - Each **Shop** may connect **multiple Channels** (Website, Facebook Messenger, WhatsApp — never assume 1 shop = 1 channel).
- **Explicit tenant isolation:** Tenant context is resolved centrally server-side from verified session membership or verified external channel mapping — never from untrusted browser payloads.
- **Persistence & jobs:** Tenant-owned tables enforce `tenant_id` (and `shop_id` where shop-scoped) with composite/tenant-safe foreign keys. Background jobs carry explicit, validated tenant context and never inherit prior job state.
- **Authorization & roles (`D2` / `P08`, locked 2026-12-27):** `Owner` (full tenant), `Admin` (delegated tenant/shop management; cannot modify Owner/tenant ownership), and `Staff` (assigned scope: `tenant`, `multi_shop`, or single `shop` via `membership_shop_scopes`; denied `403` on secrets, channels, policies, pricing, payment verification; `404` on out-of-scope shops). Full custom RBAC deferred. See [ADR 0006](../decisions/0006-tenancy-hierarchy-and-scoped-access.md).
- **Platform superadmin:** Explicitly deferred beyond first release.
- **Security invariant:** Cross-tenant and out-of-scope shop access is a critical defect (`404` no existence leak) and must be verified by automated denial tests (`NT-01`–`NT-08`).
