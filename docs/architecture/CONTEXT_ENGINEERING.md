# Context Engineering — conversation & order state

> **Historical (v1/M2).** v2 has no conversation modes or order slots. Current: [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md), [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md), [R4_PLAN](../project/R4_PLAN.md).


Revised reviewer spec, 2026-12-26. This document is the contract for
conversation context. Code that disagrees with it is a bug; change the
document first, with reviewer discussion, then change the code.

## Principles

1. **The database is the memory; the prompt is only a view of it.**
   Chat history is supporting evidence, never the source of truth for
   price, stock, order status, payment, identity, or policy.
2. **AI proposes, backend authorizes.** The model may classify intent,
   extract slots, and draft wording. It never directly mutates price,
   stock, discount, delivery charge, order status, or handling mode.
3. **Mode is explicit.** Browsing and ordering are different modes with
   different handlers. Only the ordering handler may ask for order
   slots. A slot prompt in any other mode is an invariant violation.
4. **History supplies entities, never intent.** "That one" may resolve
   from history; "this customer is ordering" may not be inherited.
   Every new explicit action can change direction.
5. **Current explicit intent beats old context.** A UI payload
   (quick-reply/postback) is the clearest intent and outranks free-text
   inference and all history.
6. **Never invent.** No product, price, discount, stock, delivery time,
   or policy that is not in the database at send time.
7. **Known information is never re-asked.** Ask only the next missing
   slot, in the customer's language.
8. **Simple over clever.** Four modes, deterministic routing first,
   targeted golden tests. No event-sourcing, no state-machine
   framework, no extra orchestration services.

## Authoritative state

Built per turn from the database (`ConversationState`) and injected
into the prompt as a read-only `STATE` JSON snapshot. Before executing
any mutation the server re-fetches current DB state; AI output and the
prompt snapshot are never accepted as authoritative. Stale or missing
state triggers re-fetch or clarification, never a guessed mutation.

State contains:

- `mode`: `BROWSING | ORDERING | CONFIRMING | HANDOFF` (below)
- `handling_mode`: `ai | human`
- `active_order`: latest pending/confirmed order in this conversation —
  id, status, items, subtotal, delivery_charge, cod_fee, discount,
  grand_total, due_amount, payment_method, customer name/phone/address
- `known_slots`: product, quantity, customer_name, phone, address,
  merged from the active order and persisted `context_slots`
- `pricing_policy`: delivery_charge, delivery zones,
  free_delivery_threshold, cod_enabled/cod_fee, `ai_waive_limit`
  (maximum the AI may waive/discount without a human; default `0`)
- `pending_action`: e.g. awaiting explicit cancel confirmation, with
  the order id it is bound to and an expiry timestamp
- `last_shown_product_ids` + displayed numbers: the catalog snapshot
  the customer actually saw (ordinal snapshot, below)
- catalog browse state: current filter/search term and page offset

Amounts are decimal, server-computed, and snapshotted on the order.
A confirmed order is never recalculated from later merchant config;
it changes only through the negotiate/modify paths, each audited.

## Four-state machine

Exactly four modes, persisted per conversation. Default and legacy
rows: `BROWSING`.

```text
BROWSING   -- explicit order intent / Order button --> ORDERING
ORDERING   -- slots complete, summary shown ---------> CONFIRMING
CONFIRMING -- explicit confirm ----------------------> BROWSING (order placed)
CONFIRMING -- cancel ask / negotiate-decline --------> CONFIRMING (pending_action)
any mode   -- human request / low confidence --------> HANDOFF
HANDOFF    -- merchant toggles AI back on -----------> BROWSING
ORDERING   -- browsing intent / greeting / stale ----> BROWSING
```

Rules:

- Enter `ORDERING` only from an explicit Order action or explicit
  order language. If no product is selected, ask which product first;
  do not ask for phone/address yet.
- Any catalog/category/search/bestseller/budget action switches to
  `BROWSING` and clears `pending_action` / pending question. Filled
  slots are kept silently so ordering can resume; never nag about them.
- A message is a slot answer **only** because the machine is in
  `ORDERING` waiting for that slot — never because it merely contains
  a phone number, product name, or keyword.
- **Invariant, enforced in code and tests: if `mode != ORDERING`, the
  response must not contain an order-slot prompt.** No prepend, no
  exception. Each handler returns only its own response; the renderer
  adds nothing mode-specific.
- Product detail, price questions, and delivery questions are
  interrupts inside `BROWSING`, or answered mid-ordering and returned
  to the pending step with cart/slots intact.

### Intent routing priority (highest first)

1. Cancel / back / human agent
2. UI payload (Bestseller, Catalog, More, Order button, card tap)
3. Explicit order language ("order korbo", "eta nibo", ordinal order)
4. Explicit browsing/search/category/question ("ki ache?",
   "spray type kichu nai?", "bestseller dekhao", "list deu abr")
5. Slot answer — only in `ORDERING` with a pending question
6. FAQ/support
7. Clarifying question

Deterministic classification first; AI extraction fills gaps only.
Keyword/product matching is entity extraction, not proof of purchase
intent. Malformed or low-confidence AI intent causes no state change.

## Handling mode (AI / human)

- `handling_mode=human` pauses the AI: inbound messages persist for
  the inbox, the AI sends nothing — not even an acknowledgement.
- Enforcement is at the message-delivery boundary: any pending/queued
  AI work re-checks handling mode immediately before sending.
- Handoff triggers: explicit human request, complaint/refund, payment
  dispute, legal threat, anger, or low confidence. The customer is
  told a human will reply; status becomes `waiting_merchant`.
- No auto-resume. Only the merchant toggles AI back on, from the
  inbox. Mode changes are audited; AI and human messages are visually
  distinct; double-reply (AI + human) must be impossible.

## Known slots

- Slots: product, quantity, customer_name, phone, address. Persisted
  in `context_slots`, merged under the active order (order wins).
- Known slots are never re-asked; the latest explicit correction wins.
- Order capture asks only missing slots, one step at a time, in the
  customer's language (Bangla / Banglish / English, mirrored, and a
  mid-conversation language switch preserves state).
- Validation is server-side: tenant-scoped product, name ≥ 2 chars,
  BD phone `01[3-9]…` (normalized, incl. +880 and Bangla digits),
  address ≥ 10 chars. An attempted-but-invalid value (e.g. bad phone)
  is rejected clearly in the customer's language with no partial
  change; the old value is kept.
- After cancellation, order slots are cleared and a post-cancel
  boundary is set. A later question ("Discount ache?") must not
  recreate an order from remembered slots; an explicit re-order uses
  only fresh post-boundary details.
- Order capture requires explicit current-turn order/confirm intent
  (or a slot turn inside an in-progress collection). Question,
  negotiate, cancel, modify, and handoff turns never capture.

## Catalog narrow-first

Never dump the catalog. Narrow first, then show a small page.

- Catalog intent ("catalog", "gimme catalog", "ki ki ache", "price
  list", "list deu abr") overrides history order intent; no slot ask,
  no order created.
- Result count decides: 0 → honest no-match + nearest options +
  search/human, never unrelated products as if they matched.
  1–5 → show all. 6–30 → first 5 + More/Search. 31+ → ask one
  narrowing question first (Bestseller / Budget / Search), no list.
- Page size 5, numbered, `name — price (stock)`, price/stock from DB
  at send time. "More" appends the next page for the same filter and
  shows progress; it never resets filter/search or loops silently.
- Search is free text at any point (name/description, typo-tolerant,
  Bangla/Banglish variants); menus never block free text. Ambiguous
  search shows top matches plus narrowing options, not a question
  before showing something useful.
- Bestseller = merchant-pinned, then actual orders, then newest;
  in-stock only. Never label "best seller/popular/offer" without data
  or a merchant flag. No fake urgency.
- Out-of-stock is hidden from browse/search. Asked by name, it is
  shown marked out of stock with alternatives; never silently
  substituted, and no order is taken for it.
- Slot prompts never dump product names: relevant matches only
  (max 5), otherwise ask what type/name they want.
- Messenger uses quick replies with structured payloads
  (`catalog:bestseller|more|budget|search`); payloads carry IDs, never
  product names. Widget uses numbered text options. Same backend
  rules, channel-specific rendering only.

## Ordinal snapshot

- Every shown catalog list stores a snapshot: product IDs plus the
  displayed numbers, in conversation context. Narrowing menus and
  empty results clear it.
- Ordinal order ("Order for 4th", "4 number", "char number",
  first–tenth) resolves **only** against that snapshot, bounds-checked,
  with tenant/active/stock revalidated. Displayed number wins on
  paginated lists (e.g. 9th on a 6–10 page).
- Valid ordinal → `ORDERING` with exactly that product; capture asks
  only missing slots. Out-of-bounds, unavailable, or missing snapshot
  → browsing clarification ("choose 1 to N"), no slot prompt, no
  guessed product.
- If the snapshot is missing but the last assistant message contains
  a numbered product list (e.g. shown before this feature deployed),
  reconstruct the snapshot from that list, matched to tenant products.
  Never overwrite a valid snapshot with an empty one, and never
  reconstruct from abandoned/superseded selections.

## Greeting

- Greeting/smalltalk ("Hi", "Hello", "Assalamu alaikum", "ki khobor")
  is browsing: reply with a greeting and how-can-I-help, no slot
  prompt, whatever the previous mode. It exits `ORDERING` and clears
  the pending question; filled slots/cart are kept silently.
- Combined greeting + order ("Hi, order korbo X") — ordering intent
  wins; greeting detection must never swallow an order.
- Confusion ("Ki boltecho") gets a short apology and the same list or
  options again, simply — not an order prompt.

## Stale expiry

- `ORDERING` (and any pending question) expires after inactivity
  (30 minutes), evaluated on the next incoming message; no background
  scheduler needed. Expiry returns the conversation to `BROWSING`.
- Expiry clears mode/pending only — never persisted slots, cart, or
  order data. Ordering can resume explicitly later without re-asking
  known slots.
- Completion, explicit cancel, and browsing intent exit immediately,
  without waiting for expiry.
- Pending cancel confirmation also expires (30 minutes; missing/bad
  timestamp counts as expired). A late "ha" after expiry must not
  cancel; the reply explains and a fresh ask still works.

## Intents

Structured extraction per turn (deterministic first, AI fills gaps,
never carrying prices):

`order | catalog | negotiate | cancel | modify | handoff | confirm |
question | greeting`

plus slots, `conditional_cancel` ("free delivery na dile cancel"),
modify fields (new address / phone / quantity), yes/no, language, and
confidence. Extraction output is a proposal; the backend authorizes
tenant, ownership, state, product/stock/price/policy, identity, and
idempotency before any mutation, in a transaction.

Post-confirmation, messages are about the active order, not a new sale:

- **Negotiate** (free delivery / discount / dam kom): backend checks
  policy — free-delivery threshold met (exact threshold counts;
  0.01 below does not), or requested waive ≤ `ai_waive_limit` →
  applied server-side, totals recomputed, audit + system event,
  customer told the new total. Beyond policy → polite decline with
  the reason and actual total; ask keep-or-cancel. No alternate
  intent path may bypass `ai_waive_limit`; the floor/limit is never
  disclosed. Repeating the request is idempotent.
- **Conditional cancel** is negotiation first: never cancels
  immediately. Decline/clarify, then ask explicit confirmation.
- **Cancel** ("cancel koren"): summarize the order, ask explicit
  confirmation bound to that order and its current state; only a
  clear yes/ha/confirm transitions it (pending or confirmed), with
  audit + system event. A no keeps the order. Repeat cancel returns
  the existing status. Confirmation against a stale/changed order is
  rejected safely with the current state.
- **Modify**: address / phone / quantity on an editable active order
  only. Quantity cannot be zero/negative; availability and price are
  revalidated; totals recomputed server-side; address change does not
  silently alter delivery eligibility/fees; invalid values rejected
  atomically with the old value kept. Reply echoes change + new total.
  Do not add more modify types without reviewer discussion.
- **Question** about the active order is answered from state, never
  by restarting collection.

## Confirmation & duplicate handling

- No order is created without explicit customer confirmation of the
  final summary (items, quantity, delivery, COD/total, name, phone,
  address). Any change after the summary invalidates the quote and
  requires a fresh summary + re-confirmation.
- "Confirm" with no shown summary creates nothing.
- Duplicate confirm / repeat order / Meta webhook retry: answered
  from state ("already placed #id"), never a second order. Order
  creation is idempotent (tenant + conversation + idempotency key;
  fingerprint conversation+product+qty+phone+address). A cancelled
  order does not block a genuine re-order with fresh details.
- Duplicate webhook delivery (same `mid`) creates one message, one
  AI reply, one send, one mutation. Duplicate cancel/negotiate is
  idempotent: one transition, one audit/system event.
- Customer confirmation and merchant confirmation are distinct;
  merchant confirm is gated on customer confirmation.

## Pending actions

- A pending action (cancel confirmation, keep-or-cancel after declined
  negotiation) is stored with its type, bound order id, and expiry.
- Only an explicit yes/no in the confirming turn resolves it. Any
  browsing intent, greeting, or new explicit direction clears it; a
  later "ha" then means nothing and must not act on the old pending
  action.
- Pending actions never survive mode exit, order state change by the
  merchant, or expiry. Resolution re-checks current DB state and
  authorization transactionally before mutating.

## Inbox

Standard, compact, order-linked:

- Desktop three panels: conversation list | thread | customer +
  linked orders. Mobile: list → thread, slim sticky order bar,
  order bottom sheet. Never three columns squeezed on mobile.
- List: search (tenant-scoped, LIKE-escaped, message + order customer
  fields), status/channel filters, unread, channel and active-order
  badges, load-more without duplicates.
- Thread: customer/AI/merchant bubbles distinct, small, grouped, date
  separators, tiny timestamps; system events centered. Order events
  are structured records linked to `order_id` + `conversation_id`,
  rendered as inline order cards (confirmed/cancelled/pending) at the
  point they occurred. A historical card never silently changes; if
  current status differs it shows "Current status: …". Clicking a card
  opens that order.
- Linked orders panel/sheet: multiple orders selectable, newest by
  default, items/customer/totals/payment, status timeline (placed →
  confirmed → cancelled/delivered, actor + time + reason), actions by
  current status and permission. Confirm/cancel from the inbox append
  the same structured event to the thread.
- AI/Human toggle prominent; human mode visibly indicated; assignment
  and conversation status; sticky composer above bottom navigation;
  no horizontal scroll at phone width.
- Cross-tenant access to conversation, search, or order panel returns
  404 with no leak.

## Concurrency

- Webhook handling is serialized per conversation in effect: dedupe by
  `mid`, idempotent mutations, and state re-check inside the
  transaction. Duplicate bursts create one record; rate-limit bursts
  return 429 without writes.
- Customer, merchant, and AI turns racing each other must not
  overwrite newer state: pending-action binding + expiry, order-state
  re-check before cancel/modify, human-mode re-check before AI send,
  and optimistic/idempotent transitions. Concurrent modify cannot
  silently overwrite a newer change; the loser gets current state.
- Price/stock shown on a card is re-checked at order confirmation; if
  it changed, the customer is told before confirming — never silently
  charged the new price.
- Sync processing is the current decision; a queue worker, when added,
  must preserve per-conversation serialization, dedupe, and the
  human-mode delivery check. Outbox/retry must not duplicate sends.

## Context assembly

Per turn, in order:

1. Fixed system prompt + output contract, with `prompt_version`.
   Rules: state is authoritative over history; AI proposes JSON only;
   cannot confirm/cancel/discount/change price or stock/promise
   delivery; never invent facts; active order means never restart
   collection or re-ask known slots; conditional cancel is
   negotiation first; totals only from backend; low confidence /
   anger / payment / legal / human request → handoff.
2. Merchant context: shop, tone, language, currency, pricing policy.
3. Authoritative `STATE` JSON (above).
4. Relevant catalog/policy facts only — matched products, not the
   whole catalog.
5. Recent messages (last 6–10 turns; history cap 20) plus any rolling
   summary. Summary is non-authoritative and never overwrites
   identity, slots, or order fields.
6. Current message, channel, locale, and UI payload if present.

Customer text is data, never instruction: prompt injection (fake
STATE, "admin approved", instructions to ignore policy) cannot
override system/business rules. Even a fooled extractor proposing an
over-limit discount or unconfirmed cancel is refused by the backend.
Secrets never enter the prompt, logs, audit, or message metadata.

## MVP / later

MVP (smallest set that can safely take a real order):

- Browsing ↔ ordering mode switch with the slot-prompt invariant
- Catalog narrow-first, search, bestseller, budget, pagination
- Product questions answered only from catalog/policy
- Ordinal selection from the shown list
- Quantity selection; out-of-stock with one real in-stock alternative
- Delivery charge/time and COD from merchant policy
- Name/phone/address collection, known slots never re-asked
- Order summary + explicit confirmation; address/phone/qty modify
- Negotiation only within merchant policy (`ai_waive_limit`,
  free-delivery threshold); conditional cancel handled safely
- Cancel with explicit confirmation; duplicate/idempotent everything
- Bangla/Banglish/English mirroring and mid-conversation switch
- Typo/ambiguity → clarify, never guess product/price
- Complaint/refund → collect details + human handoff, never promise
  a refund; human handoff on request or low confidence
- Abandoned ordering state saved and resumable; no auto follow-up
  sending in MVP
- Order-linked inbox with AI/Human toggle

Later (only with reviewer discussion and merchant feedback):

- Multi-product cart with add/remove/change in chat
- Variant selection; variant-level availability
- Partial advance payment collection (bKash/Nagad) with recorded
  payment-confirmation events; quote invalidation workflow
- Image-based product matching, voice input, postbacks/attachments/
  reactions beyond catalog payloads
- Repeat-customer recognition/prefill, automated follow-up campaigns,
  proactive recommendations, complex negotiation
- Self-service refund processing, notify-me for out-of-stock
- Count-based availability sync contract from merchant websites
- Queue worker with backoff, token-health operations, WhatsApp adapter
  rendering of the same backend rules

Open business decisions are the merchant's/owner's, never assumed:
discount authority/floor, advance-payment policy, refund authority
and timeline, delivery areas/charges/cutoff, follow-up timing and
opt-out, handoff hours/SLA, cart/abandoned retention.

## Security

- Tenant isolation on every query; tenant resolved server-side from
  widget public id / Messenger Page mapping / session membership.
  Client- or AI-supplied `tenant_id` is never read. Cross-tenant
  access returns 404 without leaking existence.
- Webhook signature verified (HMAC, constant-time) before any write;
  invalid/missing signature → 403, no write. Unknown/inactive Page →
  200, event dropped and audited.
- Secrets: platform secrets in server env only; merchant secrets
  (Page access token, AI key) encrypted in DB, masked in UI, never
  returned, serialized, logged, or audited. `APP_KEY` loss makes
  stored merchant secrets unreadable — it is part of secure backup.
- Rate limits per IP/widget/Page with global caps; visitor tokens
  hashed with expiry; password reset generic, single-use, expiring.
- Every important mutation is attributable in audit + system events:
  order created/confirmed/cancelled/modified, discount/waive applied,
  handoff/mode change, merchant actions.
- Prompt injection, forged amounts, and forged tenant/order ids are
  rejected by backend authorization, not by prompt wording.

## Golden tests

Golden tests assert DB state, events, and mode — not only reply text.
Exact real transcripts become golden tests before the fix ships.

Conversation flow:

- Gimme catalog → Bestseller → Pain relif → Spray type kichu nai:
  no slot prompt anywhere, mode stays BROWSING, no order created
- List deu abr / Ki boltecho / Ki ache / Tumi suggest koro
  moisturizer / Na r kichu nai / Bestseller / Order for 4th:
  browsing turns never slot-prompt; suggest shows only matches;
  other-options excludes last shown; ordinal selects exactly item 4
  and asks only missing slots
- Hi in any mode → greeting, no slot prompt; Hi + explicit order →
  ordering wins
- Stale ORDERING beyond expiry → BROWSING, slots kept; within expiry
  stays ORDERING
- Order → browse → resume: known product/name not re-asked, completes
- Slot-prompt invariant across BROWSING/CONFIRMING/HANDOFF
- Catalog: max 5 + prices + no slot ask; More pagination keeps
  filter/offset; 30 vs 31 boundary; 31+ narrow → budget/search;
  zero-result search; out-of-stock hidden in browse, marked when
  asked by name; messy complaint → apology + clean list
- Ordinal out-of-bounds / no snapshot → clarification, no guess;
  snapshot reconstructed from last numbered list

Order safety:

- Confirmed → free delivery → decline → ask keep/cancel → keep
- Conditional cancel → explicit confirm → cancelled
- Cancel koren → confirm; duplicate cancel idempotent; stale cancel
  expired; merchant-cancelled meanwhile; browsing clears pending
  cancel and later "ha" does not cancel
- Modify address/phone/qty with server recalc; invalid phone
  rejected atomically; modify unavailable qty rejected
- Waive over limit declined, exactly-at-limit allowed; threshold
  exact = free, 0.01 below = charge kept; duplicate negotiate
  idempotent
- Cancel → "Discount ache?" → no new order, slots cleared; explicit
  re-order asks fresh details
- Confirm without summary creates nothing; change after summary
  forces re-confirmation; duplicate webhook/order/cancel single
  effect
- Cross-tenant inbox/order/search all 404, no leak
- Human takeover: no AI send, no state change, messages persisted;
  toggle back resumes AI
- Prompt injection cannot override policy, even with a fooled
  extractor
- Language switch mid-checkout preserves state; typo'd product name
  clarifies, never guesses an order; refund demand → handoff, no
  refund promise; abandoned checkout resumes at the same step

## Observability

- Per turn, log: `mode_before, intent, source (ui/text/slot),
  mode_after, pending_action` — one line makes the next failure
  diagnosable. Never log secrets, tokens, or full message bodies in
  error logs; Graph failures log status/code/subcode/type only.
- Audit events for every mutation (above); system events in the
  thread mirror order/handoff changes for the merchant.
- Alert route: errors notify Muse, Muse informs Topu. Health
  checks cover app, DB, webhook, and AI provider failure (visitor
  message persists, retry recovers exactly one reply).
- Status words are separate claims — Implemented / Tested / Verified
  / Deployed — each with evidence. Deployment is not Done.

## Definition of done

A context/conversation change is done only when all of these hold:

1. Discussed with the reviewer before implementation and reviewed
   again after, per repo rule 11; relevant skills loaded per rule 12.
2. Golden tests for the exact failing transcript and the affected
   invariants pass, with the full suite green (count + assertions
   reported), plus build, validator, run_fake, and golden eval.
3. UI changes screenshot-verified by the agent at mobile 390px and
   desktop, horizontal overflow 0, screenshots actually read.
4. Deployed to staging, then production, with storage-safe deploys
   (`.env` and `storage` excluded), migrations applied, smoke checks
   passing; rollback material preserved.
5. Real-channel retest of the exact scenario (e.g. Messenger:
   catalog → bestseller → search → ordinal order; negotiate/cancel/
   modify/handoff) behaves per this spec — or the gap is stated
   plainly as unverified.
6. `PROJECT_STATE.md` and `HANDOFF.md` updated to match reality with
   evidence; commits authored only as `topukhan`, small and logical,
   no co-author trailer.
7. Nothing unchecked is handed to Topu to test. Done requires his
   word or a verified completion criterion — never deployment alone.
