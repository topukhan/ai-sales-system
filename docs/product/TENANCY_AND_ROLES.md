# Tenancy, Shops & Roles

- **Locked hierarchy ([INTENT.md](../../INTENT.md)):** `TENANT -> MULTIPLE SHOPS -> CHANNELS`.
  - A **Tenant** represents a merchant organization.
  - A Tenant may own **multiple Shops** (never assume 1 tenant = 1 shop).
  - Each **Shop** may connect **multiple Channels** (Website, Facebook Messenger, WhatsApp — never assume 1 shop = 1 channel).
- **Explicit tenant isolation:** Tenant context is resolved centrally server-side from verified session membership or verified external channel mapping — never from untrusted browser payloads.
- **Persistence & jobs:** Tenant-owned tables enforce `tenant_id` (and `shop_id` where shop-scoped) with composite/tenant-safe foreign keys. Background jobs carry explicit, validated tenant context and never inherit prior job state.
- **Authorization & roles:** Per-merchant roles (`owner`, `admin`, `staff`) must be enforced in Policies on every protected endpoint (especially secret rotation, channel connect/disconnect, pricing changes, and order status updates).
- **OPEN (deferred to M1, Topu approval):** Whether staff assignments are tenant-wide or optionally scoped per shop.
- **Platform superadmin:** Explicitly deferred beyond first release.
- **Security invariant:** Cross-tenant access is a critical defect (`404` no existence leak) and must be verified by automated denial tests.
