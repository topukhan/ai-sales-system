# ADR 0011 — Reliable Inbound and Outbound Messages

- **Date:** 2026-12-28 (Asia/Dhaka)
- **Status:** Accepted (Reviewer approved 2026-12-28 with one correction, applied in §3: an unclear send is never repeated automatically).
- **Depends on:** [ADR 0006](0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0007](0007-conversation-handoff-and-ai-safeguards.md)
- **Evidence:** [v2 review](../reviews/V2_ARCHITECTURE_REVIEW.md) findings 2–7, 20, 23

## Context
In M2 a queue failure lost the customer's message, because the retry was treated as a duplicate and the body was never stored. A crash in the AI step was never retried. Replies were marked sent although nothing sent them, and nothing started the handoff timer.

**Core rule: the database is the record. The queue only makes it faster.**

## Decision

### 1. Inbound
1. After the signature check, all events of one webhook are saved in one transaction with their content **encrypted**. Only then is a job dispatched.
2. If saving fails, answer `500` so the channel retries. If only the queue fails, answer `200`: the event is safe.
3. A repeated event that is finished is ignored. One that is not finished is dispatched again.
4. The job saves the customer message, marks the event processed and marks the conversation as needing a turn, **in one transaction**.
5. Every minute a sweeper re-dispatches unfinished events and conversations whose turn is overdue. A crash at any step is therefore retried.
6. After the final attempt the event is `FAILED_PERMANENT`, and the merchant sees that a message needs attention.
7. Messages of any type are saved. An image or voice note is stored as its type and reference, and is shown in the inbox. Payment images are fetched in R4.
8. Messages are ordered by the channel's time, then by ID.
9. Encrypted content is erased 7 days after processing, or 30 days after permanent failure. Both are configurable. Only the processing job decrypts it: no screen, API, log or export shows it. Deletion runs on the schedule, leaves an audit count, and can be run at once for one tenant.

**Same moment:** the customer's channel identity is unique and locked while a conversation is found or created. Two first messages create one conversation.

**Closed chat:** Messenger and WhatsApp start a new conversation. The website returns `422` and the widget starts a new one.

### 2. Outbound
1. A reply and its delivery record are saved in one transaction. A separate job sends it. No network call runs inside a transaction.
2. Every message has an origin: `ai`, `system` or `member`.
3. Just before sending, the job locks the conversation, checks again and claims the delivery, then sends after the lock is released:

| Situation | `ai` text or quote | `system` fact (order received, handoff notice) | `member` |
|---|---|---|---|
| Person took over | Skip | Send | Send |
| Chat closed | Skip | Send | Not allowed |
| Newer customer message the reply did not read | Skip, new turn | Send | Send |
| Channel's 24-hour window passed | Skip and show | Skip and show | Skip and show |

4. One delivery at a time per conversation, in order. A permanently failed one does not block the next.
5. A takeover in the moment between the claim and the provider call cannot be undone. This gap is accepted.

### 3. Delivery states

`PENDING → SENDING → SENT → DELIVERED → READ`, or `FAILED_RETRYABLE`, `UNKNOWN`, `FAILED_PERMANENT`, `SKIPPED_*`.

- **`SENT` needs evidence:** the provider's message ID, or the website widget confirming it received the message. The audit event for sending is written only then. `queued` is never shown as sent.
- A late or out-of-order status never moves a delivery backwards.
- **Unclear outcome = `UNKNOWN`,** not failed: a timeout after the request left, or a crash between the claim and the recorded answer. **It is never repeated automatically**, because avoiding a duplicate matters more than repeating. The order of steps is:
  1. If the provider accepts an idempotency key, retry with the same key. Neither Messenger nor WhatsApp is assumed to; R2 and R6 check their current documentation.
  2. Otherwise look for evidence. Each send carries our delivery ID, and both channels return it: Messenger in the echo ([`metadata`](https://developers.facebook.com/docs/messenger-platform/reference/webhook-events/message-echoes)), WhatsApp in the status ([`biz_opaque_callback_data`](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/status)). R2 and R6 confirm this with a real account. A customer pressing a button of that message is also evidence.
  3. With no evidence after 2 minutes it stays `UNKNOWN`. The chat is marked waiting for the merchant with reason `delivery_unknown`, and a person decides whether to send again. Later messages are not blocked. Evidence that arrives later still changes it to `SENT`.
- A clear refusal, such as a rate limit or an error answer, proves the message was not accepted. Only those become `FAILED_RETRYABLE` and are retried.
- An echo without our delivery ID was written by a person outside our app. It is saved as a `member` message and any waiting AI reply is skipped. The handling mode does not change.

### 4. When sending fails
- **One message fails for good:** the chat is marked waiting for the merchant with reason `delivery_failed`.
- **The channel itself fails,** for example an expired token: the channel is marked `needs_reconnect` and its deliveries pause without using up attempts. After reconnection each one is checked again before sending.
- Neither case switches the chat to `HUMAN`, because one expired token would lock every chat.

### 5. Handoff messages
- A handoff by the AI sends one notice, with unique key `handoff_ack:{conversation}:{episode}`. A member who takes a chat over is not announced (Reviewer, 2026-12-29).
- While automatic replies are off on the server, neither notice nor apology is sent, whatever time limit the shop has set (Reviewer, 2026-12-29).
- The sweeper finds due handoff timeouts every minute and sends the P03 apology by the same path. `apology_sent_at` is set only when the delivery is `SENT`; the unique key prevents a second one before that. If a person has replied or the handoff is resolved, the apology is skipped at send time.

### 6. The worker and scheduler must be visible
Without them nothing is sent. Each records a heartbeat. The dashboard warns when either has been silent for 5 minutes.

## Alternatives considered
1. **Dispatch the job after commit, without a sweeper.** Simple, but a crash between the two still loses the message. Rejected.
2. **Treat a timeout as failed and retry freely.** Sends duplicates often. Rejected.
3. **Repeat an unclear send once.** Proposed in R0 and rejected by the Reviewer: preventing duplicates comes first.
4. **A separate broker such as Kafka.** Not needed at this size, and hard for self-hosted merchants. Rejected.

## Consequences
- Queue down means late, not lost.
- "Sent" in the dashboard and audit is true.
- After an unclear send the customer may wait until a person looks. The merchant sees it at once.
- Message content is stored encrypted for a limited time, which is new personal data to protect.
- New table `message_deliveries`; new columns for encrypted content, turn state and heartbeat.

## Revisit trigger
Load that makes the one-minute sweeper slow, a channel that offers its own idempotent send, or a legal rule on retention.

## Amendment (2026-12-30, for WhatsApp; approved conditionally by the Reviewer; implemented)
WhatsApp answers a send with "accepted" and may report "failed" later. For a channel that does this:
This is an exception to §3 "never moves a delivery backwards", for such a channel only:
- `SENDING`, `SENT` (accepted only) or `UNKNOWN` may become `FAILED_PERMANENT` on the channel's own "failed" report for that message.
- After that report, neither a late `sent` report nor the late answer to our own send request undoes the failure; `delivered` or `read` still wins, being proof.
- `DELIVERED` and `READ` never go back.
- The chat is marked waiting for the merchant (`delivery_failed`); nothing is resent automatically.
- Messenger and website are unchanged.
Implemented in batch A4 ([R5_R6_PLAN](../project/R5_R6_PLAN.md)).
