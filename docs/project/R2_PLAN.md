# R2 Plan — Messenger In and Out

Scope: [AC-R2-01 to AC-R2-35](../engineering/V2_ACCEPTANCE_CRITERIA.md), design in [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md). A fixed reply stands in for the AI. No AI, catalog or order work, no WhatsApp sending (R6), no deploy.

## Design choices

1. **Nothing automatic reaches a customer unless switched on.** Until now nothing was really sent, so the built-in test answers were harmless. R2 makes sending real. A server setting chooses who answers: `off` (default), `fixed` (R2 tests) or `ai` (R3).
2. **Event content** is one encrypted column on `webhook_events`. The job carries only the event's ID, so the queue tables, Redis and failed-job records hold no message text.
3. **Webhook answer is always `200`** once saved, `500` if saving failed. Meta documents 200, not 202, and asks for an answer within 5 seconds. Only signature check and saving happen in the request.
4. **A turn** is a "needs a reply since / quiet until" mark on the conversation, moved by each new customer message. A per-conversation claim with an expiry lets the sweeper take over after a crash.
5. **`message_deliveries`** holds every send: state, attempts, next attempt, claim, provider message ID, reason. `messages.delivery_status` is replaced by it, so there is one source of truth.
6. **One outbox service** creates a message with its delivery. Member replies, automatic replies, handoff notices and apologies all use it. Nothing else may send.
7. **Provider errors** are sorted into: refused for now (retry), refused for good, channel broken, window closed, unclear. An unknown error answer counts as refused for good and is shown, never retried blindly.
8. **Lock order** gains the shared tenant lock first, then conversation, in every worker that changes a chat. This closes the possible deadlock (AC-R2-31).
9. **Ownership (AC-R2-32):** saving a token asks Meta which page it belongs to (`debug_token`, or `me` with the token), and that must be the page ID entered. A channel receives and sends only after this check. If Meta cannot be reached, the channel is saved as "not confirmed" and stays inactive. WhatsApp numbers stay unconfirmed until R6.
10. **24-hour window** is checked before sending and again from the provider's answer. No message tags are used.

## Batches

| Batch | Work | Criteria |
|---|---|---|
| B1 | Encrypted inbound, jobs by ID, sweeper, turns, new conversation after close, attachments, ad reference, retention, automatic replies off by default, type check in CI | 03, 04, 05, 06, 07, 09, 10, 15, 23, 25, 27, 28, 29, 34, 35 |
| B2 | Outbox, Messenger client, delivery states, echoes, window, broken channel, ownership check | 01, 02, 08, 16, 17, 18, 19, 20, 21, 22, 24, 30, 32 |
| B3 | Handoff notice, apology on the real scheduler, heartbeats, removal race, reassignment, inbox screen for all of it | 11, 12, 13, 14, 26, 31, 33 |

Each batch: tests first, then code, then both databases and the v1 suite. A test server that behaves like Meta stands in for Meta; it can accept, refuse, hang after accepting, and die.

## What Meta's documentation says
Read through search results on 2026-12-28, because the site is not reachable from the build environment. **Not tried with a real page.**

| Point | Source |
|---|---|
| `metadata` (under 1000 characters) comes back in the echo. No idempotency key is listed | [Send API](https://developers.facebook.com/docs/messenger-platform/reference/send-api/), [echoes](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks/webhook-events/message-echoes) |
| Delivery events always carry a watermark, sometimes message IDs; read events only a watermark | [deliveries](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks/webhook-events/message-deliveries), [reads](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks/webhook-events/message-reads) |
| Answer `200` within 5 seconds; failed calls are retried and may arrive out of order | [Webhooks](https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks) |
| 190 expired token, 551 person unavailable, 613 rate limit. The window's error code was **not found** | [Send messages](https://developers.facebook.com/documentation/business-messaging/messenger-platform/send-messages) |
| `debug_token` gives `app_id`, `is_valid` and the page's `profile_id`; `me` gives the page itself | [Debug token](https://developers.facebook.com/docs/graph-api/reference/debug_token), [Graph overview](https://developers.facebook.com/docs/graph-api/overview) |

## Risks

| Risk | Answer |
|---|---|
| Meta behaves differently from the test server | Real-page check before release, listed in R8. Error answers we do not know are shown to the merchant, not retried |
| The process dies at a bad moment | Tests kill a real process after each step |
| Large batch hides mistakes | Three batches, each reviewed and committed alone |
