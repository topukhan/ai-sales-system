# Tenancy and Roles
Every merchant is a tenant; all data, conversations, orders, jobs and channel
configs are tenant-scoped. Roles (owner/admin/staff) are per merchant.
Platform superadmin is explicitly deferred. Cross-tenant access is a critical
defect; denial must be tested, not assumed.
