# Architecture
Current prototype flow and contracts: see [architecture notes](../architecture.md)
and contracts/ in repo root. Target: shared sales domain; Website/Messenger/
WhatsApp adapters; provider/catalog plugs; business validation independent of
AI output. Stack decision for product build is a later evidence-based
milestone; M0 does not scaffold it. Decisions: [ADR index](../decisions/README.md).

Secrets ownership (platform env vs per-merchant encrypted DB):
[SECRETS_AND_TENANCY.md](SECRETS_AND_TENANCY.md).
