# AI Sales System 🤖

> **Two versions.** `main` holds v1; this page describes its Python prototype. v2, a multi-tenant Laravel platform, is being built in [platform/](platform/README.md) and is **not released**. State: [CURRENT_STATE.md](CURRENT_STATE.md).

A configurable, channel-agnostic AI sales agent. One core, any channel —
Messenger, website chat, or WhatsApp plug in through adapters; the product
catalog plugs in the same way and is normalized to one internal format.

**Live demo:** [sales.topukhan.pro.bd](https://sales.topukhan.pro.bd)

Built by [Tofayel Ahmed Topu](https://topukhan.pro.bd) — Software Engineer,
Full-Stack & AI Systems Engineering.

## How it works

```mermaid
flowchart LR
    C[Customer] --> A[Channel Adapter<br/>Messenger / Web / WhatsApp]
    A --> V[Validator Layer]
    CAT[Catalog Adapter<br/>site API / file / WhatsApp catalog] --> CORE
    V --> CORE[AI Core<br/>catalog + model + tone from config]
    CORE --> R[Reply to Customer]
    CORE --> O[Order Tool<br/>save order, notify, handoff]
    CORE --> E[Log + Eval<br/>golden-case checks]
```

- **Contracts are the only coupling.** Channel adapters produce/consume one
  message contract, catalog adapters produce one catalog contract, and
  everything configurable lives in one config contract (`contracts/`).
  Changing a channel, catalog source, or AI provider never touches the core.
- **Provider is a plug.** Gemini today (free tier); a paid provider or another
  model is a config + adapter change, never a core rewrite (`providers/`).
- **Layers with explicit dependencies.** Validator, memory, users, and orders
  live in `layers/`. A layer missing a required input errors explicitly —
  it never silently proceeds.
- **Evaluation checks facts, not exact text.** Golden cases in `eval/`
  verify prices, stock, and order facts in replies, so wording can vary
  while correctness cannot.
- **UI and connectors stay separate** from the core (`ui/`, `connectors/`):
  an admin registers users, products, catalog, and config; customers log in
  with their own ID and get isolated chats with visual product listing and
  simple stored orders.

## Run it

No dependencies — Python 3 standard library only.

```bash
# Fake end-to-end slice (fake catalog + fake message -> reply -> log)
python3 run_fake.py

# Golden-case evaluation
python3 eval/run_eval.py

# Web server (website adapter + admin/customer UI)
GEMINI_API_KEY=your_key ADMIN_KEY=your_admin_key python3 server.py
```

Secrets come from environment variables only — never from the repo or config.

## Status

In active development. The website adapter, catalog flow, order processing,
admin/customer UI, and golden-case evaluation are live in the demo above.
Messenger/WhatsApp connectors, sender verification, rate limiting, and
attachment handling are next.

## Design principles

- As simple as possible; simple means simple code, not missing basics —
  validation, duplicate checks, visible success/error feedback, and form
  reset are part of done.
- Every part configurable, detachable, pluggable. Data in and data out both
  simple.
- Security first: customer data gets the most protection; secrets in
  env/vault only.
- Test cases must stay easy — for the developer, for reviewers, and for the
  system itself.

## Engineering OS (M0)

Agents start at [AGENTS.md](AGENTS.md); product intent lives in [INTENT.md](INTENT.md), current execution state lives in [CURRENT_STATE.md](CURRENT_STATE.md), and independent review packets live in [REVIEW_PACKET.md](REVIEW_PACKET.md).

## License

[MIT](LICENSE) © 2026 Tofayel Ahmed Topu
