# ADR 0010 — Sales Turn, Tools and Order Authority

- **Date:** 2026-12-28 (Asia/Dhaka)
- **Status:** Proposed. Reviewer approved the direction on 2026-12-28; this text awaits Reviewer approval.
- **Depends on:** [ADR 0006](0006-tenancy-hierarchy-and-scoped-access.md), [ADR 0011](0011-reliable-inbound-and-outbound-messages.md)
- **Amends:** [ADR 0007](0007-conversation-handoff-and-ai-safeguards.md), [ADR 0008](0008-policy-grounding-and-ai-tool-boundaries.md), [ADR 0009](0009-orders-identity-payments-and-external-sync.md)
- **Evidence:** [v2 review](../reviews/V2_ARCHITECTURE_REVIEW.md) findings 1, 5, 8, 9, 11–13, 18–20, 23

## Context
In M2 the AI could say "order placed" while no order existed. Its order tools did nothing, their results never returned to the model, and safety depended on English phrase matching. The product must also work with no AI, with a weak AI, and with other providers attached later.

**Core rule: AI proposes. Deterministic services execute. The server states the facts.**

## Decision

### 1. One turn per conversation
1. A turn answers every customer message not yet answered. Only one turn runs per conversation at a time.
2. A turn starts after a short quiet period (default 3 seconds), so quick messages get one reply.
3. The turn records the last customer message it read. If a newer one exists when the turn is ready to save, the result is dropped and the turn runs again, at most twice. After that it replies to what it read, and the next turn handles the rest.
4. A write tool never runs for a turn that has gone stale: it checks for a newer customer message under the conversation lock.
5. The AI call happens outside any database transaction.

### 2. Tools
A tool is one plain-code class: name, description, input rules, risk (`read`, `draft`, `commit`) and `run`. It works with AI switched off. Callers are the AI, a person on a screen, or a schedule.

- **Permission:** a call runs only if the agent profile lists the tool, the caller may use it, and the conversation state allows it. Tenant, shop, conversation and caller come from the server, never from the arguments.
- **Idempotency:** the server gives every `draft` and `commit` call a key. Repeating a call returns the first result.
- **Results:** every result goes back to the model as `ok`, a fixed `code`, and data. At most 4 tool rounds per turn.
- **Record:** each call is stored with turn, tool, code and IDs. No phone number, address or key is stored there.

| Tool (sales profile) | Risk | Effect |
|---|---|---|
| `searchCatalog`, `getProductDetails` | read | Active items of this shop |
| `updateOrderDraft` | draft | Sets items, name, phone, address, area, payment method |
| `quoteOrder` | draft | Server prices the draft and queues the summary |
| `acceptQuote` | commit | Creates a `PENDING` order, only under section 3 |
| `cancelPendingOrder` | commit | Cancels after the customer's confirmed yes |
| `submitPaymentProof` | commit | Records a claim only |
| `askMerchant` | commit | Saves one unknown question (section 5) |
| `requestHumanHandoff` | commit | Moves the chat to a person |

The forbidden tools in ADR 0008 stay forbidden in every profile, and a test checks it. Tools are listed by hand and never discovered automatically.

### 3. Draft, quote, order
1. `order_drafts`: one open draft per conversation, with a version that rises on every change. It replaces `conversation_slots` and `conversation_mode`.
2. `order_quotes`: a fixed copy of lines, charges and total for one draft version. Never edited or deleted. A new quote replaces the old one.
3. `acceptQuote` succeeds only if **all** of these hold, checked in one transaction with the conversation locked:
   - the quote is the newest one, and the draft version has not changed;
   - the quote message was accepted by the channel (`SENT`, ADR 0011);
   - the customer message giving the yes came after that quote, and no newer one is waiting;
   - the chat is not closed or handed to a person;
   - price, availability and charges, checked again now, are the same.
4. If the facts changed, no order is created and a new quote is sent. If the quote was already accepted, the existing order is returned.
5. The order stores the quote and the customer message that accepted it, so the merchant can check the yes.
6. Channels that support buttons send **Confirm** and **Change** with the quote. A button carries the quote ID and needs no AI. A typed yes is read by the AI, then passes the same checks.
7. Changing a pending order makes a new quote. Accepting it creates the new order and cancels the old one with reason `replaced`, in one transaction. If the old order is no longer pending, a person handles it.
8. An unknown delivery charge does not block the order. It is saved as pending with the charge **not set** (never 0.00) and without a final total. The merchant sets it, and the new total must be sent to the customer before approval.
9. The order links the customer and the conversation. A second order in the same chat reuses that customer unless the phone differs.

### 4. Who writes what

| Server writes, from fixed Bangla and English text | AI writes |
|---|---|
| Quote, order received, order status, cancellation | Greeting, product talk, follow-up questions |
| Payment claim received, payment status | Asking for missing details |
| Refund policy (the merchant's text, word for word) | |
| Waiting, handoff and unknown-question notices | |

- The AI returns text plus a topic. For order status, payment, refund and discount topics the AI's text is dropped and the server's text is sent.
- **Number check, any language:** digits are normalised, including Bangla digits. Every number in AI text must appear in this turn's tool results, draft, policy text, or the customer's own messages. Otherwise the text is not sent. The AI gets one retry with the reason, then the server's fallback is used.
- A phrase check in Bangla, Banglish and English is a second net, never the main protection.
- Every rejected reply is recorded with a reason code.

**Known limit:** no check can catch every false sentence. Amounts written as words, or a true number put beside the wrong product, can pass. The damage is bounded: only the server's quote can be accepted, only the server sends an order number, and a person approves. R3 measures this with a real model.

### 5. Unknown question, handoff, AI not available
- **Unknown question:** saved in `merchant_questions`. The customer is told once that the shop will answer. The chat stays with the AI, which does not guess. The merchant's answer goes to the customer, and the AI may use it in that chat only. If the fact is needed for the order, the draft waits for that fact only.
- **Whole chat to a person** only for: refund or return beyond the written policy, complaint, request for a person, or merchant takeover. ADR 0007 rules then apply.
- **AI failing** (bad key, limit, outage, broken output): retry with growing delay. Then one notice per outage, chat marked waiting for the merchant with the reason. The chat is **not** switched to `HUMAN`. The next successful turn answers what is still open.
- **No AI:** `ai_source = none`. New chats start in `HUMAN` with no handoff episode, so no apology timer runs. Adding a key later affects new chats; a person switches existing ones.

### 6. Providers and profiles
- `ai_source` is `merchant` or `none` per tenant. `platform` is added when that service is built. **There is no fallback to a platform key.**
- The provider comes from the shop's saved setting through a registry. A key is sent only to its own provider. Only providers with a gateway class can be chosen; the key itself is not judged.
- `AiGatewayContract` carries messages, tool definitions, tool calls and tool results. Every gateway passes the same contract tests.
- An agent profile is code: prompt, tone and allowed tools. One profile, `sales`, exists at the start. No agent builder, router or second agent now.

### 7. Approval and payment
- One approval service moves `PENDING` to `CONFIRMED`. A person calls it, and it stores who and why. Approval never sets the customer's confirmation.
- An order a person enters must state how the customer agreed. That is stored as entered by the member.
- Unpaid advance does not block approval. The order stores that it was approved with the advance not received.
- Verifying a payment requires an amount above zero. `advance_paid` is the sum of verified amounts. Due and COD never go below zero, and overpayment is shown.
- Claims are accepted after approval. On a cancelled order the claim is saved and flagged, and the order stays cancelled.
- The same payment reference used twice in a shop gives a warning, not a rejection.

## Alternatives considered
1. **Keep one AI call and act on its tool list afterwards (M2).** Cheaper, but the AI speaks before it knows the result. This caused finding 1.
2. **Detect "yes" with word lists.** Fails for Banglish and for "yes, but 2 pieces". Rejected; buttons cover the exact case.
3. **A second AI that checks the first.** Adds delay and cost, and can be wrong the same way. Rejected for customer chat.
4. **Many agents with a router.** Shopping and ordering are one conversation. Deferred.

## Consequences
- An order can exist only with a priced quote the customer saw and answered.
- A weak or free model gives weaker replies, not wrong orders.
- Order messages sound less varied, because the server writes them.
- New tables: `order_drafts`, `order_quotes`, `merchant_questions`, `tool_calls`. Removed: `conversation_slots`, `conversation_mode`.

## Revisit trigger
Automatic approval, the platform AI service, a second agent profile, or R3 results showing that false statements still get through too often.
