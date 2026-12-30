# R4 Plan — Orders and Payments in Chat

Scope: [AC-R4-01 to AC-R4-31](../engineering/V2_ACCEPTANCE_CRITERIA.md), design in [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md) §3, 4, 7 and [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md). A customer orders by chat, the merchant approves. No website widget (R5), no WhatsApp sending (R6), no external catalog (R7), no final UI (R8), no deploy.

**Status:** built as B1–B9 (`731d79b`, 2026-12-30) from revision 3; §8 answered by Topu. Conditionally approved after the build, conditions open: [R4_REPORT.md](R4_REPORT.md). The text below is the design as written before coding. **Risk level: high** (order and payment rules).

### Changed in revision 3
1. §8 holds Topu's decisions; no question is open.
2. How to pay is explicit: payment accounts of the shop, written by the server (§3.5).
3. After Messenger's 24 hours an **Owner or Admin** may tell the total by phone, write that down and approve (rule 1).
4. A product without a price is not ordered; the team is told, the rest goes on (§3.4). Payment pictures are for Owner and Admin only (§3.11).
5. Customer texts say "our team", not "the shop", and do not speak in the first person (§6). The R3 texts that say "the shop" are listed there as one small task in B9.

**Core rule: AI proposes. Deterministic services execute. The server states every amount.**

## 1. The flow

1. **Collect.** The customer names products, name, phone, address and area. The AI, or a person on the order form, writes them into the **draft** of the chat.
2. **Quote.** The server prices the draft, stores a fixed copy and sends it with the buttons **Confirm** and **Change**.
3. **Yes.** A button press or a typed yes. The server checks everything again and creates one `PENDING` order. The customer gets the order number.
4. **Missing charge.** If a charge was not set, the merchant enters it and the customer gets the total.
5. **Payment, at any time.** "I paid" or a screenshot is saved as a claim. Owner or Admin enters the amount that really arrived. This never holds the order back.
6. **Approval.** A member approves or cancels. The customer is told which, never why it was cancelled.

**Without AI** the chat is with a person, who does steps 1 and 2 on the order form. When the customer presses Confirm or answers, that person creates the order and the server stores how the customer agreed. Same services, same prices.

**An admin can create an order from a chat at any time**, whether the AI is on, off or not available: take the chat over (a closed chat is reopened first), fill in the form, create the order. Takeover needs no AI. If Messenger no longer allows a message, the quote is saved without sending and the member writes how the customer agreed. Staff can do the same, as their role allows today. Only a customer without any chat is not covered (§8, 8).

## 2. What exists and what is missing

Read in the code on 2026-12-29. Existing order code comes from M2: it creates an order directly from a request and knows no draft, quote or yes.

| AC | Exists | Missing or wrong | Batch |
|---|---|---|---|
| 01 | Webhook, turn, tools, sending. An order wish goes to a person | Draft, quote, acceptance, order tools | B5 |
| 02 | `ClaimWords` refuses "order placed" in three languages | Test with order tools present | B5 |
| 03 | `message_deliveries` knows what was `SENT` | Nothing links a quote to its message | B2, B5 |
| 04, 05 | – | Quotes, comparison with today's facts, buttons | B2, B4, B5 |
| 06 | One turn per chat; repeated webhooks ignored; unique order key | One order per quote | B2, B5 |
| 07 | Catalog, areas and policy are written under the shop's lock | `OrderService::createOrder` reads prices **before** its transaction and without a lock | B2 |
| 08 | Takeover and turn both lock the chat | `createOrder` does not lock the chat | B2, B5 |
| 09 | – | Draft version, net against a misread yes | B5 |
| 10 | The AI is told "not set" | `OrderPricingCalculator` turns no area and no fee into **0.00**; the columns cannot be empty (rule 1) | B1, B2 |
| 11 | – | Setting the charge, sending the total, the check (rule 1) | B3 |
| 12 | – | `confirmOrder` **fills in** `customer_confirmed_at` itself (rule 2) | B2, B3 |
| 13 | `POST /orders` for members | No quote, no record of how the customer agreed, no screen | B2, B8 |
| 14 | Off, ask, required and amount can be set | `confirmOrder` **refuses** an unpaid order; the amount is never used; nowhere to say how to pay (rule 3, §3.5) | B1, B3 |
| 15 | Order row locked | Approve then cancel both succeed, because an approved order may be cancelled (rule 4) | B3 |
| 16 | Zero refused | With no amount, the claimed or the full due amount is **taken as paid** | B3 |
| 17 | Sum and due | More than due is refused; the verified amount is not on the payment row | B3 |
| 18 | Locks and state check | Test with two processes | B3 |
| 19 | The inbox shows "Image" | Claims by chat, the picture itself | B7 |
| 20, 21, 22 | – | A claim needs an order, and is refused on cancelled or paid orders; no check of repeated references | B7 |
| 23 | Customer created with the order | The chat is not linked, so a second order makes a second customer | B2 |
| 24 | Warning flag | It also warns about the customer's own earlier order | B2 |
| 25, 26 | – | Everything | B6 |
| 27 | Cancelling by a member | Cancelling by the customer | B6 |
| 28 | Low stock can be set | The warning | B3, B8 |
| 29 | Nothing cancels automatically | Age on the screen; a test | B8 |
| 30 | Handoff reason, free cancel reason | Quote results, a code for the cancel reason | B2, B3, B6 |
| 31 | Tools are listed in `config/assistant.php` | Proof, see §3.7 | B5, B6 |

Also missing: any order screen in v2, phone numbers in Bangla digits (`PhoneNormalizer`), and reading a pressed quick reply (`MessengerWebhook` keeps only its text).

## 3. Design choices

**1. Draft.** One row per chat, used again for the next order. Its version rises with each change and never goes back. After an order the items are cleared; name, phone and address stay. The draft holds product IDs and quantities, never prices.

**2. Quote.** A fixed copy of lines, charges, total, advance, name, phone and address for one draft version. Only its result is written later: `accepted`, `replaced` or `outdated`, with reason and time.
- The same draft with the same facts gives the same quote again, not a second one.
- Without name, phone and address there is no quote; the tool names what is missing and the AI asks for it. A total question before that is handled as in R3.
- At most 10 different products, so that it fits into one Messenger message. More go to a person.

**3. Not set is not zero:** rule 1 in §3a.

**4. Price 0** means price not set (R3). Such a product is never quoted and never ordered, not by a person either, until the merchant enters the price. `setOrderItem` refuses it and the server saves a question for the team, as R3 does for open questions: the chat stays with the AI and the customer gets the existing text "your question was passed on". The other products go on.

**5. Payment method** is `cod` or `prepaid`. The five values in the code today include names of payment services; they go. `cod` is used when the shop offers it, unless the customer wants to pay before. An advance is a setting of the shop, not a method.

**How to pay** is a list of payment accounts in the shop's settings:

| Field | Values |
|---|---|
| Method | bKash, Nagad, Rocket |
| Type | Send Money, Payment, Cash Out |
| Number | a valid mobile number |

- A shop can have none, one or several, plus one optional note in its own words. Owner and Admin edit them.
- The **server** writes one line for each account, for example `বিকাশ (Send Money): 01XXXXXXXXX`: in a quote with an advance or prepayment, and in the answer to a question about paying. The note follows word for word.
- The model does not get the numbers and never writes one. A number it invents is refused by the existing number check.
- No account saved: "our team will tell you how to pay".

**6. Acceptance.** All of these are checked in one transaction:
- the quote is the newest and fits the draft version;
- the chat is open. For a yes to the AI: the chat is with the AI and no newer customer message waits. For a person: the chat is with a person;
- there is evidence of the yes: rule 2 in §3a;
- **second net for a typed yes (§9.3):** a number, a question or a word such as "but", "kintu", "কিন্তু", "না" stops it. This list can only stop an order, never make one. The customer gets the quote again and can press the button;
- prices, charges, advance and availability, read again under lock, are the same.

If the yes itself fails (old, not sent, changed facts), no order is made and the current quote is sent. If the chat is with a person or closed, nothing is sent. If the quote was already accepted, the existing order is the answer.

**7. No change in the core (AC-R4-31).** The core is `ConversationTurns`, `TurnCommit`, `TurnResult`, `AssistantLoop`, `ToolRunner`, `Tool`, `ToolContext`, `InputRules`. R4 does not touch these files; the report shows the empty diff. This works because:
- a tool writes its own result under the lock and checks there that its turn is not out of date (ADR 0010 §1.4);
- `OrderReplies` then looks up what this turn stored and gives `ServerReplies` the text. The model never carries an amount;
- a tool that needs a person returns the existing code `handoff_requested`;
- `InputRules` has only required, flat fields, so the draft gets two small tools instead of one (§9.1).

| Tool | Input | Effect |
|---|---|---|
| `setOrderItem` | product_id, quantity (0 removes) | Changes the draft; returns what is still missing |
| `setOrderDetail` | field (name, phone, address, area, payment_method), value | The same |
| `quoteOrder` | – | Stores the quote. The model is told "will be sent", without amounts |
| `acceptQuote` | – | §3.6 |
| `startOrderChange` | order_id | Loads a pending order into the draft, to replace it |
| `cancelPendingOrder` | order_id | First call asks the customer, second call after the yes cancels |
| `submitPaymentProof` | reference | Adds the reference to the claim, only if the customer really wrote it |

**8. Who sends what.**

| Message | Origin | Why |
|---|---|---|
| Quote, question before cancelling (by the AI turn) | `ai` | Must not go out after a takeover or a newer message |
| Order received, cancelled at the customer's wish | `system`, saved with the order change | A fact. It is sent even if the turn is thrown away afterwards |
| Quote sent by a person, total, approved, cancelled by the shop | `member` | A person's act. It must also work with `AUTO_REPLY=off`. The text about a cancellation gives no reason; an admin who wants to say it writes an ordinary reply. The AI never says it |

An AI answer about something else ("do you also have caps?") is checked as in R3 and sent as well. If the AI fails after an order or quote was stored, that result still goes out, without an outage notice.

**9. Buttons** are Messenger quick replies: title at most 20 characters, payload `quote:{id}:confirm`. The turn handles a press **before** the AI and without it, so ordering works during an outage. In a chat with a person a press creates nothing; the order form shows it.

**10. Changing and cancelling.** Accepting a changed quote creates the new order and cancels the old one with code `replaced`, together. A person gets the chat if the old order is not pending any more or has a claim or payment. An approved order is changed or cancelled by a person only. A customer's yes to "cancel?" needs the same evidence as a yes to a quote (rule 2).

**11. Payment claims are found by the server, not the AI (§9.4).** When a message is saved, with AI or person: words such as "I paid" (`PaidWords`), or an image while an order of this chat waits for money, make one claim for that message.
- One open order: linked to it. Several: not linked, a person chooses. None open and exactly one cancelled: linked and flagged. Otherwise not linked.
- The picture is fetched by a job, only for claims: Meta's hosts only, HTTPS, no redirects, at most 5 MB, checked to be an image, stored privately, kept as long as the order, shown only to Owner and Admin. Staff see that there is a claim, not the picture. If the address has expired, the claim says "look in the channel's inbox".
- A person can also mark any message as a claim, or remove a wrong one with a reason.

**12. Money.** `advance_paid` is always the sum of the verified amounts. Due is total minus paid, never below zero; what is above is shown as overpaid. COD is the due amount for `cod`, else 0. One function computes it, with exact decimals. `payment_status` follows from claims and payments and never blocks anything.

**13. Approval** needs all of: `PENDING`, the customer's yes (rule 2), no empty amount and a total the customer was sent or told (rule 1), and the order version the member saw (rule 4). Payment is **not** among them (rule 3). It stores who, when and an optional note.

**14. Customer.** The first order links customer and chat. A second order uses the same customer unless the phone differs. The duplicate warning is given only for a phone that belongs to **another** customer. Nothing is merged.

**15. Low stock** is worked out when the merchant looks, not stored: an ordered product is low or out of stock, with the number of other pending orders that contain it. So both orders show it, the older one too. Nothing is reserved.

## 3a. The four rules the Reviewer asked for

Approved by the Reviewer as design, 2026-12-29. New since then: only "told by phone" in rule 1, from §9.5 and Topu's answer 5.

### Rule 1 — An unknown amount is "not set", never 0.00
**Fault today:** `app/Domain/Orders/Services/OrderPricingCalculator.php` starts with `0.00` when there is no delivery area and when `cod_fee` is empty. The migration `..._000006_create_orders_and_messages_tables.php` gives `delivery_charge` and `cod_fee` the default 0 and forbids an empty total, so the order itself says 0.00.

| Amount | Has a value | Is not set |
|---|---|---|
| Delivery charge | The area is an active area of the shop: its charge, 0.00 only if the merchant typed 0. The free-delivery limit is on and reached: 0.00 | The customer's area is unknown or not listed, or the shop has no areas |
| COD fee | `cod_fee` is saved, 0.00 only if the merchant typed 0. Method is `prepaid`: 0.00, the fee does not apply | COD and `cod_fee` was never saved |
| Method | COD is offered or not, as saved | The shop saved no payment settings at all. Then the COD fee is not set either |
| Total, due, COD amount | Every part is known | **One** part is not set |

- **Data:** empty means not set; the defaults of 0 are dropped. The database checks it too: the total is empty exactly when a charge or fee is empty, and a `confirmed` order has a total.
- **Lock:** quote and acceptance read area, policy and products under the shared lock on the shop, then lock the chat. Filling in a missing amount locks chat and order. Only an **empty** amount can be filled, 0 must be typed on purpose, and the order version rises.
- **Flow:** the order is saved as `PENDING`. The merchant fills in what is missing. The server computes the total and sends it. Approval is possible once that message is `SENT`, `DELIVERED` or `READ`.
- **Told by phone:** if the total was not sent and Messenger's 24 hours are over, an Owner or Admin can approve after telling the customer the total by phone. They must write that down in the same request. Stored on the order: note, member, time. Not for Staff, never by the AI, and not while a message can still be sent.
- **Customer sees:** "Delivery: not set yet, our team will tell you" and the same for the total. Later one message with charge and total.
- **Merchant sees:** "Not set" with a field, never 0.00; then "Total sent", why not, or "Total told by phone by Rahim" with note and time. The API gives `null`. The rows in `SetupStatus` that announce 0.00 change with it.
- **Refused:** approval with an empty amount, or before the total was sent or told: `422` with that reason.
- **Criteria:** AC-R4-10 (release blocker), 11.
- **Tests:** `OrderAmountsTest` (each cell of the table), `UnknownChargeTest` from the webhook to the outgoing text, the inbox and the order, in three languages: no area, unlisted area, no COD fee, no payment settings, typed 0; nowhere does "0.00" appear for an unknown amount. `OrderApprovalTest`: not filled in; filled in but the total pending, skipped, failed, unknown; then sent. Told by phone: Admin after 24 hours succeeds; without a note, by Staff, or within 24 hours `422` or `403`.

### Rule 2 — An order holds the evidence of the customer's yes
**Fault today:** `app/Application/Orders/OrderService.php`, `confirmOrder`, writes `customer_confirmed_at ?? now()`: the merchant's approval invents the customer's yes. `createOrder` stores nothing about a yes.

An order can be created only together with its evidence, in the same transaction. There are three kinds:

| Source | What must be true | What is stored |
|---|---|---|
| `button` | A signed webhook brought the press, it carries the ID of this quote, and the quote belongs to this chat. The press proves that the quote arrived | The customer message with the press |
| `message` | The quote message is `SENT` (or `DELIVERED`, `READ`), and **every** customer message of the turn was written after it, by the channel's time | The last customer message of the turn |
| `member` | A person entered the order and writes how the customer agreed (required text, for example "by phone") | Member, text, time |

- With the AI on, a press or yes counts only if no newer message waits and nobody took the chat over. In a chat with a person, that person creates the order; if the customer pressed the button, the press is stored as the evidence.
- **Not evidence:** a yes before the quote was sent; a quote that was skipped, failed or `UNKNOWN`; an old quote; a call of the AI by itself; the approval.
- **Data:** `quote_id`, `customer_yes_source`, `customer_yes_message_id`, `customer_yes_note`, `customer_yes_member_id`, `customer_confirmed_at` (time of the yes). Written once by `OrderAcceptance`, by nothing else, never changed. The database refuses a `confirmed` order without them.
- **Lock:** the chat, so that a takeover, a newer message or a second yes waits.
- **Customer sees:** the quote again if the yes did not count; else the order number.
- **Merchant sees:** next to the order the quote as sent, when it was sent, and the customer's own words or press with the time; or "Entered by Rahim: by phone". If the total was not known yet: "The customer agreed before the total was known".
- **Refused:** approval without evidence: `422`, and the evidence stays empty.
- **Criteria:** AC-R4-03, 05, 08, 12, 13.
- **Tests:** `OldQuoteTest` (each line under "not evidence"), `MessengerButtonTest` (press for a quote of another chat or shop), `PersonOrderTest` (no text: `422`; press in a chat with a person), `OrderApprovalTest`: an order without evidence is refused and still has none afterwards; approval changes none of the fields.

### Rule 3 — An unpaid advance never stops an order, and is on record
**Fault today:** `confirmOrder` refuses `awaiting_payment` and `proof_submitted`. `app/Domain/Tenancy/Enums/AdvanceRule.php` passes on only "required", as the value that blocks. `advance_amount` is saved and never used. `PaymentForm.vue` tells the merchant that "Required" blocks.

- The quote copies rule and amount; the amount is at most the total, or the products if the total is not set. A later change of the setting does not touch the order.
- The order is created with **off, ask and required** alike. Any member who may handle orders can approve it, paid or not.
- At approval the server, not the member, reads the verified sum and stores one of: `not_asked`, `received`, `part_received`, `not_received`, with the amount asked and the amount received at that moment. An unchecked claim counts as **not** received. For `prepaid` the amount asked is the total.
- Nothing is forgiven: due stays total minus verified payments. A later payment lowers the due amount; the record of the approval stays.
- **Data:** `advance_rule`, `advance_amount`, `advance_at_approval`, `advance_received_at_approval`. `advance_payment_mode` is dropped.
- **Lock:** approval and verification both lock the order, so the record shows the sum before or after a payment, never half.
- **Customer sees:** the advance as information in the quote, worded for "ask" or "required", with the payment accounts. Nobody but a member approves, and neither the AI nor the server ever says that money arrived or that an order is approved because of money.
- **Merchant sees:** "Advance 200 not received. The full 1270 stays due." before approving, and "Approved by Rahim, advance not received" afterwards. A warning, not a refusal.
- **Criteria:** AC-R4-14; with 16 to 18 for the amounts.
- **Tests:** `AdvanceRuleTest`: three rules × nothing, claim only, part, all; each order is created and approved, the stored state and the due amount are right. `SameMomentApprovalTest`: approval and verification together.

### Rule 4 — Approve against cancel: one wins, the other is told
**Fault today:** `app/Application/Orders/OrderCancellationService.php` cancels every order that is not cancelled yet. If one member approves and another cancels at that moment, the lock only puts them in a row and **both** succeed; the second never learns of the first.

- Every order has a `version`. It rises with each change of status or of an amount asked for. Approve, cancel and "fill in the charge" send the version the member saw. Without it, or with an old one: `422`, nothing changes.
- A repeated request of the same member (double click) gets the first result again.

| First | Second, at the same moment | Result of the second |
|---|---|---|
| Approve | Cancel by a member | `422`: "Rahim approved this order at 14:05. It was not cancelled." |
| Cancel | Approve | `422`: "Rahim cancelled this order at 14:05. It was not approved." |
| Approve | Approve by another member | `422` with the name |
| Approve | The customer cancels, or accepts a change | Not done; the chat goes to a person (AC-R4-26, 27) |
| The customer cancels, or accepts a change | Approve | `422` with what the customer did |
| Charge filled in | Approve with the old total | `422`: the total changed, look again |

- Cancelling an approved order stays possible, but only on purpose: with the new version, after seeing that it is approved.
- **Lock:** tenant (shared), chat, order. Version and status are read after the lock.
- **Customer sees:** exactly one message, about what won.
- **Merchant sees:** the text above and the order as it is now.
- **Criteria:** AC-R4-15, 26, 27.
- **Tests:** `SameMomentApprovalTest` and `SameMomentChangeTest`: two real processes for each row, in both orders; statuses, texts, audit rows and the **one** message at the Meta stand-in. `OrderApprovalTest`: no version, double click, cancelling an approved order on purpose.

## 4. Data and states

One new migration. No earlier migration is edited.

| Table | Change |
|---|---|
| `order_drafts` (new) | chat (unique), version, items, name, phone, address, area text, zone ID, payment method, `replaces_order_id` |
| `order_quotes` (new) | chat, draft version, `turn_message_id` or member, the fixed copy, result, reason, time |
| `orders` | `quote_id` (unique), `replaces_order_id`; the evidence of the yes (rule 2); approval: who, when, note; the advance (rule 3); ID of the message with the total, or who told it by phone, when and the note; `cancel_requested_message_id`, `cancellation_code`; `version` (rule 4). Method, delivery charge, COD fee, total, due and COD amount may be empty (rule 1) |
| `order_payment_submissions` | order may be empty; chat, message (unique), verified amount, reference in comparable form, flag, state of the picture |
| `shop_policies` | `payment_accounts` (list of method, type, number) and an optional `payment_note` (§3.5); drops `advance_payment_mode` |
| `conversation_slots`, `conversations.conversation_mode` | removed (ADR 0010), in B9 |

- **Order:** `PENDING → CONFIRMED | CANCELLED`, `CONFIRMED → CANCELLED`. Unchanged. An order leaves `PENDING` only through a person, the customer's confirmed cancellation, or a replacement.
- **Quote:** open → `accepted`, `replaced` or `outdated`. Whether it was sent is read from its delivery, never copied.
- **Cancel codes:** `customer_request`, `replaced`, `merchant` (with the member's words).

`POST /orders` in its present form is removed (§9.8): it creates orders without a quote. New requests under the chat: read and save the draft, make a quote (send it or not), create the order from a quote. Under the order: set the charge, approve, cancel, verify. Chat requests need `HUMAN` mode, like a manual reply.

## 5. Same moment, repeats and locks

**Lock order, everywhere:** tenant (shared) → shop (shared, only when prices are read) → customer identity → conversation → order → payment. Drafts and quotes are covered by the lock on the conversation. Setup and catalog changes hold the shop's lock alone and never lock a chat, so no circle is possible. All locks come before the first plain read. No request to AI or Meta runs inside a transaction.

| Repeated | Recognised by |
|---|---|
| Change of the draft | Same values: nothing changes, the version stays |
| Quote | Draft version and facts |
| Order | Unique `quote_id`; the first order is returned |
| "Order received" and other order messages | Unique key per order and kind |
| Claim | One per customer message |
| Approve, cancel, set charge, verify | Rule 4: state and order version; the same person repeating the same request gets the same answer |

| Same moment | Result |
|---|---|
| Two yes, button and typed yes (06) | The second waits for the chat and finds the order |
| Yes and price change (07) | The shop's lock decides. Price first: new quote. Yes first: order at the quoted price |
| Yes and takeover (08) | Yes first: order, and "received" is still sent. Takeover first: no order; the person sees the yes |
| Approve and approve, or cancel (15) | Rule 4 |
| Approve and accepted change (26) | Approve first: no new order, a person gets the chat. Change first: the approval gets `422` |
| Verify twice (18) | The second finds it verified |
| New message during acceptance | Message first: the tool stops as out of date. Order first: the next turn sees the order |

A process that dies after the order is saved: "order received" was saved with it. The repeated turn gets the same order and sends nothing twice.

## 6. What the customer is told

**Bangla: approved by Topu (2026-12-29), with one wording change that is applied below:** "our team" (আমাদের টিম) in place of "the shop" (দোকান), and no first person for what the system did ("your order has been taken"). **Banglish and English** follow the same rule; Topu was shown two examples of them and asked only for this change. None promises a time. Amounts are written as today (`1200 টাকা`, `1200 taka`, `1200 BDT`).

Example of a quote, in English:

> Your order:
> White Panjabi M: 2 x 600 BDT = 1200 BDT
> Products: 1200 BDT
> Delivery (Inside Dhaka): 60 BDT
> Cash-on-delivery fee: 10 BDT
> **Total: 1270 BDT**
> Name, phone, address
> If everything is right, press "Confirm" or write "yes". To change something, write what.

| Text | Bangla | Banglish | English |
|---|---|---|---|
| Quote, first line | আপনার অর্ডারের হিসাব: | Apnar order er hisab: | Your order: |
| Facts changed | কিছু তথ্য বদলেছে। নতুন হিসাবটি দেখে নিন: | Kichu tottho bodleche. Notun hisab ta dekhe nin: | Something has changed. Please check the new summary: |
| Replaces an order | এটি আপনার অর্ডার #:order এর বদলে হবে। | Eta apnar order #:order er bodole hobe. | This will replace your order #:order. |
| Second order | এটি একটি আলাদা নতুন অর্ডার। অর্ডার #:order আগের মতোই থাকবে। | Eta alada notun order. Order #:order ager motoi thakbe. | This is a separate new order. Order #:order stays as it is. |
| Labels | পণ্যের দাম, ডেলিভারি, ক্যাশ অন ডেলিভারি ফি, মোট | Ponner dam, Delivery, Cash on delivery fee, Mot | Products, Delivery, Cash-on-delivery fee, Total |
| Amount not set | এখনো ঠিক হয়নি, আমাদের টিম আপনাকে জানাবে | ekhono thik hoyni, amader team apnake janabe | not set yet, our team will tell you |
| Advance: ask | চাইলে :amount অগ্রিম দিতে পারেন। | Chaile :amount advance dite paren. | You may pay :amount in advance if you like. |
| Advance: required | আমাদের টিম :amount অগ্রিম চায়। | Amader team :amount advance chay. | Our team asks for :amount in advance. |
| Prepaid | ডেলিভারির আগে পুরো টাকা দিতে হবে। | Delivery er age puro taka dite hobe. | The full amount is paid before delivery. |
| How to pay | পেমেন্ট করার নিয়ম: বিকাশ (Send Money): 01XXXXXXXXX | Payment korar niyom: bKash (Send Money): 01XXXXXXXXX | How to pay: bKash (Send Money): 01XXXXXXXXX |
| How to pay, not set | কীভাবে পেমেন্ট করবেন, আমাদের টিম আপনাকে জানাবে। | Kivabe payment korben, amader team apnake janabe. | Our team will tell you how to pay. |
| Ask for the yes | সব ঠিক থাকলে "নিশ্চিত করছি" চাপুন বা "হ্যাঁ" লিখুন। কিছু বদলাতে চাইলে লিখে জানান। | Shob thik thakle "Confirm korchi" chapun ba "ha" likhun. Kichu bodlate chaile likhe janan. | If everything is right, press "Confirm" or write "yes". To change something, write what. |
| Buttons | নিশ্চিত করছি / বদলাতে চাই | Confirm korchi / Bodlate chai | Confirm / Change |
| After "Change" | কী বদলাতে চান, লিখুন। | Ki bodlate chan, likhun. | What would you like to change? |
| Order received | আপনার অর্ডার নেওয়া হয়েছে, ধন্যবাদ। অর্ডার নম্বর #:order। আমাদের টিম দেখে নিশ্চিত করবে। | Apnar order neoya hoyeche, dhonnobad. Order number #:order. Amader team dekhe confirm korbe. | Your order has been taken, thank you. Order number #:order. Our team will check and confirm it. |
| Total is known now | অর্ডার #:order: ডেলিভারি :delivery, মোট :total। | Order #:order: delivery :delivery, mot :total. | Order #:order: delivery :delivery, total :total. |
| Status: pending | অর্ডার #:order আমাদের টিম এখনো নিশ্চিত করেনি। | Order #:order amader team ekhono confirm koreni. | Our team has not confirmed order #:order yet. |
| Approved; also status | আমাদের টিম আপনার অর্ডার #:order নিশ্চিত করেছে। | Amader team apnar order #:order confirm koreche. | Our team has confirmed your order #:order. |
| Cancelled; also status | আপনার অর্ডার #:order বাতিল হয়েছে। | Apnar order #:order cancel hoyeche. | Your order #:order has been cancelled. |
| Ask before cancelling | অর্ডার #:order বাতিল করবেন? | Order #:order cancel korben? | Do you want to cancel order #:order? |
| Its buttons | হ্যাঁ, বাতিল / না, থাক | Ha, cancel / Na, thak | Yes, cancel / No, keep it |

A claim gets the existing text `PAID_CLAIM`. When an approved order is asked about ("when does it come?"), the status is sent and the question goes to the team. If the chat has no order, only the question goes to the team.

### Existing R3 texts that say "the shop"

One small task in B9: only `ServerTexts.php` and the tests that quote these texts. The new forms are proposals after Topu's rule. Only these words change, not when a text is sent.

| Text | Bangla | Banglish | English |
|---|---|---|---|
| `HANDOFF_NOTICE` | ঠিক আছে, আমাদের টিমের একজন মানুষ এখন থেকে reply দেবেন। একটু অপেক্ষা করুন। | Thik ache, amader team er ekjon manush ekhon theke reply diben. Ektu opekkha korun. | Okay, a person from our team will reply from now on. Please wait a moment. |
| `REFUND_INTRO` | রিফান্ড ও রিটার্ন নিয়ে আমাদের নিয়ম: | Refund ar return niye amader niyom: | These are our rules on refunds and returns: |
| `QUESTION_PASSED_ON` | আপনার প্রশ্নটি আমাদের টিমকে জানানো হয়েছে। টিম থেকে আপনাকে উত্তর দেওয়া হবে। | Apnar proshnoti amader team ke janano hoyeche. Team theke apnake uttor deya hobe. | Your question has been passed to our team. They will answer you. |
| `COD_FEE_NOT_SET` | ক্যাশ অন ডেলিভারি আছে। অতিরিক্ত ফি আছে কি না, আমাদের টিম আপনাকে জানাবে। | Cash on delivery ache. Extra fee ache kina, amader team apnake janabe. | Cash on delivery is available. Our team will tell you whether there is an extra fee. |
| `COD_NOT_OFFERED` | ক্যাশ অন ডেলিভারি নেই। কীভাবে পেমেন্ট করবেন, আমাদের টিম আপনাকে জানাবে। | Cash on delivery nei. Kivabe payment korben, amader team apnake janabe. | Cash on delivery is not offered. Our team will tell you how to pay. |
| `COD_NOT_SET` | ক্যাশ অন ডেলিভারি আছে কি না, আমাদের টিম আপনাকে জানাবে। | Cash on delivery ache kina, amader team apnake janabe. | Our team will tell you whether cash on delivery is available. |
| `PAYMENT_CHECK` | পেমেন্ট যাচাই করে আমাদের টিম। | Payment jachai kore amader team. | Payments are checked by our team. |
| `PAID_CLAIM` | আপনার পেমেন্টের বিষয়টি আমাদের টিম যাচাই করে জানাবে। | Apnar payment er bepar ta amader team check kore janabe. | Our team will check your payment and tell you. |

With payment accounts saved, the second sentence of `COD_NOT_OFFERED` gives way to the account lines (B5).

## 7. Batches

**Order of approval:** no batch starts before the Reviewer authorizes coding.

**The open points of R3/B4 are unchanged.** [R3_B4_RESULTS.md](R3_B4_RESULTS.md) lists them: the discount text followed by "passed to the shop", garbled letters, `no_settings`, `sum` and `compare`, the handover notice, "I asked the shop" said twice, gaps in the records. R4 neither fixes nor reopens nor recounts them, and changes no word list, evaluation case or result for them. The wording task in §6 follows Topu's rule about "our team" and closes none of these points. The AI prompt changes only where it speaks about ordering; no collection of use cases is built into it (Topu, 2026-12-29). If that shifts an R3 case, the report says so; it is not tuned.

Tests first, then code, then both databases, the v1 suite and the type check. "Same moment" tests use two real processes, as in `SameMomentTest`. The person's way is built before the AI's, so that it is proven to work alone. Files in *italics* are small changes. Batches above 5 files are marked; each can be reviewed in the two halves given.

| Batch | Files | Criteria | Tests |
|---|---|---|---|
| **B1 Amounts** | migration; `OrderAmounts` (replaces `OrderPricingCalculator`); `PhoneNormalizer`; `ShopPolicySettings` (payment accounts) with *`AdvanceRule`*; `SetupStatus` with *`PaymentForm.vue`* | base for 10, 14, 17 | `OrderAmountsTest`: rule 1, free delivery, advance above total, prepaid, decimals. `ShopSetupTest`: payment accounts (none, several, wrong number, Staff refused), `SetupStatusTest` |
| **B2 Draft, quote, order by a person** (7 files: first draft and quote, then acceptance and requests) | `OrderLock`, `OrderDrafts`, `OrderQuotes`; `QuoteText` with `OrderTexts`, `OrderAcceptance`, `ChatOrderController` | 07, 10, 13, 23, 24; rule 2; services for 03–06, 08, 30 | `PersonOrderTest`: no AI key, from form to order, all requests over HTTP; starting with the AI on, off, in an outage, from a closed chat and after 24 hours; a product without a price is refused. `UnknownChargeTest`, person's part. `QuoteTextTest`: longest quote in three languages below 2,000 characters. `SameMomentOrderTest`: price change in both orders |
| **B3 Approval and payment** | `OrderApproval` (with the charge), `OrderCancellationService`, `PaymentService`, `OrderController`, `OrderWarnings` | 11, 12, 14, 15, 16, 17, 18, 28 | `OrderApprovalTest`: rules 1 (with told by phone), 2, 4; the text about a cancellation holds no reason. `AdvanceRuleTest`: rule 3. `PaymentAmountTest`: none, zero, less, equal, more, parts. `SameMomentApprovalTest`: 15, 18, rules 3 and 4. `LowStockWarningTest` |
| **B4 Buttons** | `OutgoingMessage`, `MessengerSender`, `DeliverySender`, `MessengerWebhook`, `InboundEvent` with *`CustomerConversations`* | button part of 01, 05, 06 | `MessengerButtonTest`: request to the Meta stand-in, press by signed webhook, foreign or invented payload. Events stored before the update can still be read |
| **B5 Ordering by AI** (about 10 files: first tools, then replies) | `SetOrderItem`, `SetOrderDetail`, `QuoteOrder`, `AcceptQuote`; `OrderReplies`, `ServerReplies`, `SalesTurnResponder`, `ShopFacts`, `SalesPrompt`, `ChangeWords`; small: *`KnownNumbers`*, *`RequestHumanHandoff`* (reason `wants_to_order` goes), *config* | 01, 02, 03, 04, 05, 06, 08, 09, 10, 31 | `ChatOrderTest`: 01 from webhook to inbox, in three languages; one product without a price beside one with a price; the account lines come from the server. `UnknownChargeTest`: 10 through the chat. `FalseOrderClaimTest`: 02. `OldQuoteTest`: 03, 04, 05, also skipped, failed and unknown sending. `YesButTest`: 09, also when the model wrongly accepts. `SameMomentYesTest`: 06, 08. `OrderProcessDeathTest` |
| **B6 Change, cancel, status** | `StartOrderChange`, `CancelPendingOrder`, *`OrderAcceptance`*, *`OrderReplies`*, *config* | 25, 26, 27, 30 | `OrderChangeTest`, `CustomerCancelTest`, `OrderStatusTest`, `OrderReportFactsTest`; `SameMomentChangeTest`: 26 |
| **B7 Claims** | `PaymentClaims`, *`CustomerConversations`*, `SubmitPaymentProof`, `FetchClaimImageJob`, `PaymentClaimController` | 19, 20, 21, 22 | `PaymentClaimTest`: with AI and with a person. `ClaimImageTest`: foreign host, redirect, too large, no image, expired, Staff, admin of another shop |
| **B8 Screens** | `OrdersPage.vue`, `OrderDetail.vue`, `ChatOrderForm.vue`, `ClaimList.vue`, *`ChatSummary`* with *`ConversationThread.vue`* | 13, 19, 28, 29; what the merchant sees in 01, 08, 10, 11, 14, 22, 24, 26 | Chromium at 360 and 1280 px, `TypeCheckTest`. `PendingOrderAgeTest`: weeks later, after the real scheduler ran |
| **B9 Close** | new language cases for ordering, wording of the R3 texts (§6, its own commit), removal of slots and `conversation_mode` (mechanical, many files), report | evidence for 09 and 31 | Whole suite; opt-in run with a real model, only if the Reviewer authorizes it: orders, "yes, but", changes. False statements counted as in R3 |

**Screens** only have to work: list of orders (pending first, with age and warnings), one order with its actions, the order form in the chat, a button on a message to mark it as a payment. Rules stay on the server, so R8 can replace all of it.

**Existing tests that change because the rule changed:** `OrderAndPaymentLifecycleTest` (orders without a quote, blocked approval, claim on a cancelled order), `AdvanceRuleTest`, `SetupStatusTest`, `RejectedChangeAuditTest`, `ReleaseGateArchitectureAndParityTest`, `AiTopicTest`, and the two evaluation cases that expect a handover because R3 had no orders (`order_wish`, `order_status`). Each change is named in the report. The stored R3 results stay untouched.

AC-R4-10 closes a release blocker; with AC-R3-06 done, it also closes AC-R1-05.

## 8. Topu's decisions (2026-12-29)

| # | Subject | Decision | Where |
|---|---|---|---|
| 1 | Texts | Bangla approved, with "our team" for "the shop" and no first person | §6 |
| 2 | How to pay | Payment accounts with method, type and number, more than one allowed, optional note. The server writes the lines | §3.5 |
| 3 | Advance | Information only; no connection with creating an order. Whether money arrived is not the AI's part, and the AI never says an order is approved because of money | Rule 3 |
| 4 | Product without a price | No order for it. The team is told; the other products go on | §3.4 |
| 5 | Total after Messenger's 24 hours | An admin tells it by phone, writes that down and approves. Never the AI | Rule 1 |
| 6 | Cancelled order | The customer is told that it was cancelled. The reason only if an admin writes it; never by the AI. The approval message is among the approved texts | §3.8, §6 |
| 7 | Payment pictures | Visible to the shop's admin. Topu named **no period**; the recommendation stands: as long as the order | §3.11 |
| 8 | Orders without a chat | Not now. But an admin can create an order from a chat at any time, AI on, off or unavailable | §1 |
| 9 | Discount on one order | Not now | Not built |

"Admin" is read as the roles Owner and Admin, as for checking payments today.

**For information:** an unset COD fee counted as 0 until now. By the Reviewer's correction it is "not set", like the delivery charge, and the merchant fills it in (rule 1).

## 9. Decisions for the Reviewer — technical

**Approved by the Reviewer as design, 2026-12-29.** All are built as described, except 9.2, which was a proposal outside the design and stays out. "If rejected" is kept as the record of the alternative.

**9.1 Two draft tools, and `startOrderChange`**
- **Against ADR 0010 §2:** `updateOrderDraft` becomes `setOrderItem` and `setOrderDetail`. `startOrderChange` is not in the ADR's list.
- **Criteria:** 01, 09, 25, 31.
- **If the decision is wrong:** more calls for one order; the model may use up its 4 rounds or save the product but not the address. No wrong order follows, because there is no quote without all details. If the model forgets `startOrderChange`, a second order is quoted instead of a change; the quote says "separate new order".
- **If rejected:** one tool with optional fields. Then `InputRules` and the gateway's description of tools change, and AC-R4-31 ("no change in the tool core") cannot be met as written. A change would be marked by an order ID in `quoteOrder`.
- **Test:** `ChatOrderTest` (all details in one message, and one by one within 4 rounds), `OrderChangeTest` (with and without the tool), the empty diff of the core files.

**9.2 A price answer without contact details**
- **Against ADR 0010 §3.2:** a second kind of quote: products and area only, no buttons, cannot be accepted. **Not in the design or a batch now**, because it touches the recorded `sum` point of B4.
- **Criteria:** none asks for it. It would affect 03 (must never become an order) and 30 (stored like a quote).
- **If the decision is wrong:** with it, a customer may take the price answer for an order and say yes; nothing is ordered and the customer waits. Without it, a total question before name and address gets no total, as in R3.
- **If rejected:** nothing changes in this plan.
- **Test, if accepted:** a yes after a price answer creates no order and asks for the missing details; the answer is replaced by the real quote.

**9.3 A word list that can stop a typed yes**
- **Against ADR 0010, alternative 2:** the ADR rejects word lists for *finding* a yes. This one only *stops* a yes that the model reported, when the message has a number, a question or a word like "but".
- **Criteria:** 09; also 01 and 03.
- **If the decision is wrong:** real yeses are stopped ("ha, 60 taka thik ache"). The customer gets the quote once more and can press the button; some may give up.
- **If rejected:** "yes, but 2 pieces" depends on the model alone. If it wrongly accepts, a pending order for 1 piece exists until a person notices. The stricter alternative is that only the button counts; then typed yeses go to a person, and R5 and R6 need buttons from the start.
- **Test:** `YesButTest`: three languages, with a model that wrongly calls `acceptQuote`; plain yeses in three languages must pass.

**9.4 The server finds payment claims when the message arrives**
- **Against ADR 0010 §2:** there `submitPaymentProof` makes the claim. Here the server makes it and the tool only adds the reference.
- **Criteria:** 19, 20, 21, 22.
- **If the decision is wrong:** pictures of products and sentences that only sound like "paid" become claims. The merchant has to remove them. No amount changes, because only a person verifies.
- **If rejected:** only the tool and members make claims. Then a screenshot sent during an AI outage, or in a chat with a person, is just "Image" until somebody marks it, and the model has to guess what a picture is that it cannot see.
- **Test:** `PaymentClaimTest`: with AI, AI down, with a person; a repeated webhook gives one claim; a product picture without an open amount gives none; removing a wrong claim changes no amount.

**9.5 "Told in another way" in place of a sent total**
- **Against ADR 0010 §3.8:** the ADR says the new total must be **sent**. Topu decided the business side (§8, 5); the rule is in rule 1.
- **Criteria:** 10 and 11. The wording of AC-R4-11 ("the new total is sent") needs the addition "or, after Messenger's 24 hours, told by phone by an Owner or Admin with a note". This is recorded before B3 starts.
- **If the decision is wrong:** a member writes "told" without telling, and the customer learns the total at the door.
- **If rejected:** after 24 hours the order stays pending until the customer writes again; then the total is sent. The order can always be cancelled.
- **Test:** `OrderApprovalTest`, as in rule 1.

**9.6 A payment on a cancelled order can be verified**
- **Against ADR 0010 §7:** the ADR saves and flags the claim and is silent on verifying. The code today refuses it.
- **Criteria:** 21; also 16 to 18.
- **If the decision is wrong:** somebody takes "paid" for "the order is alive" and sends the goods. The status stays `CANCELLED`, and the screen says "Cancelled, but 500 was paid".
- **If rejected:** the claim stays flagged for good; money that arrived is not on record in the app, and the merchant has to remember to give it back.
- **Test:** `PaymentClaimTest`: verify on a cancelled order: sum right, status, version and cancel reason unchanged, no message to the customer.

**9.7 The order number is the database ID**
- **Against ADR 0010:** nothing; the ADR says only that the server alone sends the number.
- **Criteria:** 01.
- **If the decision is wrong:** numbers jump, and show how many orders all shops have together. Changing it later confuses customers who hold an old number. It opens no access: every request checks tenant and shop.
- **If rejected:** a number per shop, from a counter row that is locked last, just before the order is saved. One more table, and orders of one shop wait for each other for a moment.
- **Test:** `ChatOrderTest`: the number in the message is the one the merchant sees; a number of another shop gives `404`. If rejected: two orders at the same moment get two numbers without a gap.

**9.8 `POST /orders` without a quote is removed**
- **Against ADR 0010:** nothing; it follows from "an order can exist only with a priced quote". Named here because a working request disappears.
- **Criteria:** 12, 13.
- **If the decision is wrong:** a caller we do not know gets `405`. In v2 no screen uses it, only tests do.
- **If rejected:** the address stays but requires a quote ID and rule 2. Leaving it as it is would allow orders without a quote or a yes.
- **Test:** `PersonOrderTest`: the old request creates nothing; the new way creates the same order at the same price. The existing tests that use the old request are changed and named in the report.

## 10. Risks

| Risk | Answer |
|---|---|
| The model picks the wrong area ("Mirpur" → "Outside Dhaka") or product | The quote names both; the customer and then a person check. Counted in B9 |
| The model takes a change for a new order | The quote says "separate new order"; the merchant sees both |
| The model hears a yes that was none | Rule 2, the net in §9.3, order only `PENDING`, the yes is shown beside the order |
| The net stops a real yes too often | The quote comes again with the button. Counted in B9 |
| Clocks of server and Meta differ | A very quick typed yes may get the quote again. A button does not depend on it |
| A picture is no payment | It is only a claim, marked "not checked". A person removes it |
| Pictures from outside: false address, harmful file, expired link | Rules in §3.11; expired is shown, not hidden |
| Meta's rules for quick replies, webhook form and picture hosts are known only from search results; its documentation was not reachable during design | Read it before B4 and B7; try with a real page before a merchant uses it |
| Reading prices under lock works only for stored products | External sources cannot be chosen before R7. R7 must refresh **before** the lock |
| Name, phone and address go to the merchant's AI provider | They already do, in the chat. They are not written into `tool_calls`, the log or the audit |
| `test-sales` holds an older v2 database | It already has to be made new because of R3 |
| R4 is large | Nine batches. After B3 a person can do everything over HTTP, after B5 the AI too; the screens for it come in B8 |

## Decision added 2026-12-30 (Topu): website chats

A total saved or loaded in a website chat does not mean the customer saw it. The customer must confirm. Until the widget has a Confirm button (R5 adds it), an Owner or Admin approves a website order whose charge was filled in later by recording, with a required note, that the customer agreed. No 24-hour wait; Staff cannot. This replaces "the total counts as seen" for website chats.

## Added 2026-12-30: stage of a draft

See [R4_STAGE_NOTE.md](R4_STAGE_NOTE.md).
