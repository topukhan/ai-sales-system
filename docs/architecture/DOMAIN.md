# Domain boundaries (M1)
- Tenancy: merchant, team, roles, channel connections. Trusted tenant
  resolution per channel; never client-supplied tenant_id.
- Catalog: products, sources, sync, filesystem-disk media. Source is price/
  stock authority.
- Conversation: conversations (open/waiting_customer/waiting_merchant/
  handoff/closed), messages (delivery states separate), idempotency keys.
- AI orchestration: provider plug + capability checks; AI proposes, app
  authorizes. No direct order/price/stock mutation by AI.
- Orders: validated order tool only, duplicate-order protection, audit log.
- Channels: website widget adapter first; Messenger/WhatsApp adapters later,
  same message contract, no domain rules in adapters.
