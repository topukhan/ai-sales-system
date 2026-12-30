# Queue & Async AI Reply — design (not implemented)

> **Historical (v1/M2).** v2 answers from queued jobs. Current: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md).


Status 2026-12-25: queue config exists (database driver default,
`failed_jobs` database-uuids), but no job classes; AI reply is synchronous
in the widget message request. Verified by code read + IndependentRetestTest
outage case (message persisted, 202, retry = exactly one reply).

## Why not implement yet
Sync path already meets correctness gates (no lost message, no duplicate
reply/order, manual reply during outage). Async adds a worker process to
operate on a 2GB VPS (supervisor/systemd, restart, monitoring) — an
operational decision tied to cutover, not a code-only change. Implementing
without the worker running would silently delay every AI reply.

## Design when approved
- `ProcessAiReply` job: tenant_id + conversation_id + visitor message id;
  re-validate tenant ownership inside the job (never trust payload alone).
- Idempotent: reply row keyed by source message id (unique), so job retry
  cannot duplicate the assistant reply — same invariant as sync path.
- Tries 3, backoff 10/60/300s; final failure leaves message for merchant
  manual reply + audit `ai.reply_failed` (error class only, no secrets).
- Dispatch after commit; sync fallback flag `AI_ASYNC=false` default until
  worker verified on staging.
- Worker: one systemd unit, `queue:work --tries=3 --timeout=60`, memory
  capped; `queue:failed` checked in observability checklist.

## Gate to implement
Owner approves worker operation at cutover; staging worker smoke
(dispatch → reply visible via polling → kill worker → manual reply still
works → restart → backlog drains, no duplicates).
