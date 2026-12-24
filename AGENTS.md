# AGENTS.md — for any agent working in this repo

Read README.md first: working rules + design principles live there.
This file is the short operating manual for Muse, other agents,
reviewer agents, and future Topu.

## Rules
1. Every step needs Topu's verification, validation, approval before the next.
2. Decisions are Topu's. Suggest like a mentor; never decide silently.
   Topu does not want easy — he wants advanced, optimized, minimum
   five steps ahead of him in thinking: his thinking may be basic or
   not how it normally works, Muse's must be far more advanced, so
   Muse catches early if we are heading the wrong way. Mistakes are
   normal and part of learning; we just modify. Never simplify a
   design or explanation below what the real system needs; bring the
   advanced option first.
3. If you don't know, say so. Never hallucinate.
4. Contracts are the only coupling between parts. Fixed skeleton,
   customizable rules inside (config), never headless customization.
5. Layer dependency: a layer missing its required input errors explicitly,
   never silently proceeds.
6. Simple, clean, not verbose, not easily breakable. UI only where needed.
7. Security top-notch. Secrets never in repo/config — env/vault only.
8. Small logical commits, authored as topukhan <topukhan735@gmail.com>,
   no co-author trailers.

## Folder structure
- `contracts/` — message, catalog, config contracts (rules, not code)
- `adapters/` — channel adapters + catalog adapters (plug in/out)
- `core/` — AI Core; sees only contract formats
- `layers/` — validator and future hooks (planning, guardrails, ...)
- `eval/` — test cases; verification must stay easy for everyone
- `examples/` — fake data for the end-to-end slice
- `skills/` — reusable skills/playbooks for agents working on this system
- `docs/` — architecture notes and decisions

## Verify before claiming done
- `python3 run_fake.py` must pass (validator OK + reply + log).
- Test cases in `eval/` must pass once they exist.
- Deployment is not done. Done = Topu's word or a verified criterion.

- UI and connectors stay SEPARATE from the main system (Topu, 2026-12-23):
  pages in ui/, channel connectors in connectors/, never merged into
  core. Admin configures adapters/connectors and API settings.
- Simple means simple code, NOT missing basics (Topu, 2026-12-23):
  every form gets validation, duplicate checks, a visible success/error
  message, and form reset after success — without being told.
- UI basics without being told (Topu, 2026-12-23): toast on
  success/error, loading/typing state, disabled-while-busy buttons,
  hover/active feedback, small transitions. Interactive is default.
