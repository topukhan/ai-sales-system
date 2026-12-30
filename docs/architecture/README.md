# Architecture
`main` holds v1. v2 (`platform/`, not released) is a Laravel modular monolith: Messenger in and out, AI with the merchant's own key, chat orders.

- Current design: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md), [critical flows](CRITICAL_FLOWS.md).
- Old prototype: [architecture notes](../architecture.md).
Decisions: [ADR index](../decisions/README.md).

Secrets ownership (platform env vs per-merchant encrypted DB):
[SECRETS_AND_TENANCY.md](SECRETS_AND_TENANCY.md).
