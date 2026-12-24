# Database ownership (M1)
Shared MySQL schema. Every merchant-owned row carries tenant_id + FK +
index; policies enforce access; cross-tenant denial tests mandatory.
Platform rows (plans/billing) deferred. External message id unique per
channel account. Orders/conversations/messages/audit are tenant-owned.
Files via filesystem disk abstraction, paths tenant-prefixed.
