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
