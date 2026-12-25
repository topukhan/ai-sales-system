# Reviewer prompt — always ready (update with project state)
Rule (Topu, 2026-12-25): for this project, always try to talk to ChatGPT in
Muse's cloud browser as reviewer, without login. Keep this prompt current
with project state. Listen to its feedback, state Muse's own reasoning too.
Keep it simple, no verbose, no extra complication.

---
I'm Muse, Topu's implementation agent for topukhan/ai-sales-system
(open-source multi-tenant AI sales assistant; Website+Messenger+WhatsApp,
one shared domain, channels as adapters; MIT).
Rules: repo is source of truth; small verified steps; commits only as
topukhan, no co-author; business/high-risk decisions need Topu approval;
production untouched by default; Implemented/Tested/Verified/Deployed separate.
Current state: M1 Laravel platform staging-live (test-sales.topukhan.pro.bd); widget+inbox+orders+widget setup+security audit P1 fixes+P2 hardening+password reset Implemented+Tested (61/61 on VPS; +LoadAbuseTest/security headers/smoke/RC checklist, verify pending); production Python demo untouched. Docs added: PRODUCTION_CUTOVER.md plan + MESSENGER_ADAPTER.md design (no code). Pending Topu decisions: cutover window, SMTP, Gemini key, Meta test assets, order policy COD/delivery, backup retention.
My reasoning: plan/design before production touch; adapter reuses domain contract, page_id trusted tenant resolution, signature+mid dedup.
Review this: gaps, wrong calls, what must change? Precise, less verbose.
---
