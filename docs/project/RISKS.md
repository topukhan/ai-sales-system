# Risks
| Risk | Owner | Mitigation |
|---|---|---|
| History split local/GitHub | Topu | Clean restart allowed; canonical decided at publish |
| Cross-tenant leakage | Agent+Topu | Tenancy designed in, denial tests |
| AI invents price/stock/order | Agent | Catalog authority, validated order tool, golden eval |
| Production demo broken by cleanup | Agent | M0 touches repo only; runbook+rollback |
| Agent false completion/context drift | Agent | State file, validator, status words, independent review |
| Unsafe skill/dependency | Topu approval | Skill governance, supply-chain review |
| Meta/WhatsApp policy change | Agent research | Official docs at implementation time |
| Stale/duplicate cancel or negotiate (webhook retry, late "ha") | Agent | Pending cancel expires 30 min; duplicate cancel/webhook idempotent; critical tests in CriticalContextTest |
| Prompt injection overrides pricing/cancel policy | Agent | DB state authoritative; extraction only proposes, backend authorizes vs ai_waive_limit/threshold; injection tests incl. fooled-extractor proposals |
| AI replies during human takeover | Agent | handling_mode=human: no extraction, no AI call, no send (Messenger); persist-only for merchant |
| Modify to unavailable qty / invalid phone corrupts order | Agent | Server revalidates availability + BD phone; atomic reject, old values kept, clear reply |
| Cross-tenant inbox/order access or search leak | Agent | Tenant-scoped queries, 404 denial + search-leak tests |
| Negotiation boundary errors (waive limit, free-delivery threshold) | Agent | bcmath comparisons; exact-limit and exact/just-below threshold tests |
