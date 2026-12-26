# Independent Reviewer Guide

This repository uses an **agent- and model-neutral independent review loop**. Reviewer (Architecture Authority) does not rely on any agent's private chat history — every significant plan or diff is reviewed directly from repository files.

## Reviewer Reading Order
1. [AGENTS.md](../../AGENTS.md) — authority hierarchy, gates, and standards.
2. [INTENT.md](../../INTENT.md) — locked architectural direction and `OPEN` business decisions.
3. [CURRENT_STATE.md](../../CURRENT_STATE.md) — current milestone, branch, verification evidence, and blockers.
4. [REVIEW_PACKET.md](../../REVIEW_PACKET.md) — active review packet (changes, research, test strategy, evidence, open questions, required approvals).

## Reviewer Authority & Checklist
- **Owns:** Architecture review, module boundaries, engineering standards, significant implementation plans, and significant diff reviews. Cannot override Topu's explicit business decisions.
- **Verify:**
  - Alignment with `TENANT -> MULTIPLE SHOPS -> CHANNELS` modular monolith direction.
  - Strict separation of domains (catalog/inventory/orders, customer identity/ad attribution, provider-neutral AI, queued idempotent webhooks).
  - Security & tenant-isolation invariants (explicit server-side context, RBAC, no secrets leaked).
  - Honest verification evidence (never accept unexecuted test claims or self-approved high-risk work).
  - Respond cleanly with **APPROVE**, **CHANGE** (exact required edits), or **BLOCK** (critical finding).
