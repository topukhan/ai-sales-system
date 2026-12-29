# R4 Plan — Orders and Payments in Chat

Scope: [AC-R4-01 to AC-R4-31](../engineering/V2_ACCEPTANCE_CRITERIA.md), design in [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md) §3, 4, 7 and [ADR 0009](../decisions/0009-orders-identity-payments-and-external-sync.md). A customer orders by chat, the merchant approves. No website widget (R5), no WhatsApp sending (R6), no external catalog (R7), no final UI (R8), no deploy.

**Status:** design, not reviewed. **Risk level: high** (order and payment rules): the Reviewer approves the plan, Topu decides the questions in §8.

**Core rule: AI proposes. Deterministic services execute. The server states every amount.**

## 1. The flow

1. **Collect.** The customer names products, name, phone, address and area. The AI, or a person on the order form, writes them into the **draft** of the chat.
2. **Quote.** The server prices the draft, stores a fixed copy and sends it with the buttons **Confirm** and **Change**. A total question gets the same kind of answer.
3. **Yes.** A button press or a typed yes. The server checks everything again and creates one `PENDING` order. The customer gets the order number.
4. **Missing charge.** If a charge was not set, the merchant enters it and the customer gets the total.
5. **Payment, at any time.** "I paid" or a screenshot is saved as a claim. Owner or Admin enters the amount that really arrived. This never holds the order back.
6. **Approval.** A member approves or cancels. The customer is told.

**Without AI** the chat is with a person, who does steps 1 and 2 on the order form. When the customer presses Confirm or answers, that person creates the order and the server stores how the customer agreed. Same services, same prices.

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
| 10 | The AI is told "not set" | `OrderPricingCalculator` turns no area and no fee into **0.00**; the columns cannot be empty | B1, B2 |
| 11 | – | Setting the charge, sending the total, the check | B3 |
| 12 | – | `confirmOrder` **fills in** `customer_confirmed_at` itself | B3 |
| 13 | `POST /orders` for members | No quote, no record of how the customer agreed, no screen | B2, B8 |
| 14 | Off, ask, required and amount can be set | `confirmOrder` **refuses** an unpaid order; the amount is never used; nowhere to say how to pay | B1, B3 |
| 15 | Order row locked | Approve then cancel both succeed, because an approved order may be cancelled | B3 |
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
- **Name, phone or address missing:** the quote is only a price answer. It has no buttons and cannot be accepted. This answers "how much in total?" with the server's figures.
- At most 10 different products, so that it fits into one Messenger message. More go to a person.

**3. Not set is not zero.** Delivery charge, COD fee and total may be empty. One empty amount means no total. An area counts only when it is one of the shop's areas. Reaching the free-delivery limit gives 0.00, because the merchant chose that.

**4. Price 0** means price not set (R3). Such a product cannot be quoted. The shop is asked, and the customer can go on with other products.

**5. Payment method** is `cod` or `prepaid`. The five values in the code today include names of payment services; they go. `cod` is used when the shop offers it, unless the customer wants to pay before. An advance is a setting of the shop, not a method.

**6. Acceptance.** All of these are checked in one transaction:
- the quote is the newest, complete, and fits the draft version;
- the chat is open and with the AI, and no newer customer message waits;
- **button:** it carries the ID of this quote and is the last message. The press itself proves that the quote arrived;
- **typed yes:** the quote message is `SENT`, and every message of this turn was written after it;
- **typed yes, second net:** a number, a question or a word such as "but", "kintu", "কিন্তু", "না" stops it. This list can only stop an order, never make one. The customer gets the quote again and can press the button;
- prices, charges, advance and availability, read again under lock, are the same.

If the yes itself fails (old, not sent, changed facts), no order is made and the current quote is sent. If the chat is with a person or closed, nothing is sent. If the quote was already accepted, the existing order is the answer.

**7. No change in the core (AC-R4-31).** The core is `ConversationTurns`, `TurnCommit`, `TurnResult`, `AssistantLoop`, `ToolRunner`, `Tool`, `ToolContext`, `InputRules`. R4 does not touch these files; the report shows the empty diff. This works because:
- a tool writes its own result under the lock and checks there that its turn is not out of date (ADR 0010 §1.4);
- `OrderReplies` then looks up what this turn stored and gives `ServerReplies` the text. The model never carries an amount;
- a tool that needs a person returns the existing code `handoff_requested`;
- `InputRules` has only required, flat fields, so the draft gets two small tools instead of one.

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
| Quote sent by a person, total, approved, cancelled by the shop | `member` | A person's act. It must also work with `AUTO_REPLY=off` |

An AI answer about something else ("do you also have caps?") is checked as in R3 and sent as well. If the AI fails after an order or quote was stored, that result still goes out, without an outage notice.

**9. Buttons** are Messenger quick replies: title at most 20 characters, payload `quote:{id}:confirm`. The turn handles a press **before** the AI and without it, so ordering works during an outage. In a chat with a person a press creates nothing; the order form shows it.

**10. Changing and cancelling.** Accepting a changed quote creates the new order and cancels the old one with code `replaced`, together. A person gets the chat if the old order is not pending any more or has a claim or payment. An approved order is changed or cancelled by a person only. A customer's yes to "cancel?" needs the same proof as a yes to a quote (§3.6).

**11. Payment claims are found by the server, not the AI.** When a message is saved, with AI or person: words such as "I paid" (`PaidWords`), or an image while an order of this chat waits for money, make one claim for that message.
- One open order: linked to it. Several: not linked, a person chooses. None open and exactly one cancelled: linked and flagged. Otherwise not linked.
- The picture is fetched by a job, only for claims: Meta's hosts only, HTTPS, no redirects, at most 5 MB, checked to be an image, stored privately, shown only to members of the shop. If the address has expired, the claim says "look in the channel's inbox".
- A person can also mark any message as a claim, or remove a wrong one with a reason.

**12. Money.** `advance_paid` is always the sum of the verified amounts. Due is total minus paid, never below zero; what is above is shown as overpaid. COD is the due amount for `cod`, else 0. One function computes it, with exact decimals. `payment_status` follows from claims and payments and never blocks anything.

**13. Approval** needs: `PENDING`, the customer's yes on record, no empty amount, and the total told to the customer. It stores who, when, an optional note, and whether the advance was unpaid. A person who approves or cancels sends the order version they saw. If it changed meanwhile, they get `422` with who did what.

**14. Customer.** The first order links customer and chat. A second order uses the same customer unless the phone differs. The duplicate warning is given only for a phone that belongs to **another** customer. Nothing is merged.

**15. Low stock** is worked out when the merchant looks, not stored: an ordered product is low or out of stock, with the number of other pending orders that contain it. So both orders show it, the older one too. Nothing is reserved.

## 4. Data and states

One new migration. No earlier migration is edited.

| Table | Change |
|---|---|
| `order_drafts` (new) | chat (unique), version, items, name, phone, address, area text, zone ID, payment method, `replaces_order_id` |
| `order_quotes` (new) | chat, draft version, `turn_message_id` or member, the fixed copy, `is_complete`, result, reason, time |
| `orders` | `quote_id` (unique), `replaces_order_id`; how the customer agreed: source (`button`, `message`, `member`), message ID, note, member; approval: who, when, note, advance unpaid; advance rule and amount; ID of the total message or how it was told; `cancel_requested_message_id`, `cancellation_code`; `version`. Delivery charge, COD fee, total, due and COD amount may be empty |
| `order_payment_submissions` | order may be empty; chat, message (unique), verified amount, reference in comparable form, flag, state of the picture |
| `shop_policies` | adds `payment_instructions` (question 2); drops `advance_payment_mode` |
| `conversation_slots`, `conversations.conversation_mode` | removed (ADR 0010), in B9 |

- **Order:** `PENDING → CONFIRMED | CANCELLED`, `CONFIRMED → CANCELLED`. Unchanged. An order leaves `PENDING` only through a person, the customer's confirmed cancellation, or a replacement.
- **Quote:** open → `accepted`, `replaced` or `outdated`. Whether it was sent is read from its delivery, never copied.
- **Cancel codes:** `customer_request`, `replaced`, `merchant` (with the member's words).

`POST /orders` in its present form is removed: it creates orders without a quote. New requests under the chat: read and save the draft, make a quote (send it or not), create the order from a quote. Under the order: set the charge, approve, cancel, verify. Chat requests need `HUMAN` mode, like a manual reply.

## 5. Same moment, repeats and locks

**Lock order, everywhere:** tenant (shared) → shop (shared, only when prices are read) → customer identity → conversation → order → payment. Drafts and quotes are covered by the lock on the conversation. Setup and catalog changes hold the shop's lock alone and never lock a chat, so no circle is possible. All locks come before the first plain read. No request to AI or Meta runs inside a transaction.

| Repeated | Recognised by |
|---|---|
| Change of the draft | Same values: nothing changes, the version stays |
| Quote | Draft version and facts |
| Order | Unique `quote_id`; the first order is returned |
| "Order received" and other order messages | Unique key per order and kind |
| Claim | One per customer message |
| Approve, cancel, set charge, verify | State and order version; the same person repeating the same request gets the same answer |

| Same moment | Result |
|---|---|
| Two yes, button and typed yes (06) | The second waits for the chat and finds the order |
| Yes and price change (07) | The shop's lock decides. Price first: new quote. Yes first: order at the quoted price |
| Yes and takeover (08) | Yes first: order, and "received" is still sent. Takeover first: no order; the person sees the yes |
| Approve and approve, or cancel (15) | The second has an old version: `422` with name and action |
| Approve and accepted change (26) | Approve first: no new order, a person gets the chat. Change first: the approval gets `422` |
| Verify twice (18) | The second finds it verified |
| New message during acceptance | Message first: the tool stops as out of date. Order first: the next turn sees the order |

A process that dies after the order is saved: "order received" was saved with it. The repeated turn gets the same order and sends nothing twice.

## 6. What the customer is told

**All texts are drafts and need Topu's approval.** None promises a time. Amounts are written as today (`1200 টাকা`, `1200 taka`, `1200 BDT`).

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
| Amount not set | এখনো ঠিক হয়নি, দোকান আপনাকে জানাবে | ekhono thik hoyni, dokan apnake janabe | not set yet, the shop will tell you |
| Advance: ask | চাইলে :amount অগ্রিম দিতে পারেন। | Chaile :amount advance dite paren. | You may pay :amount in advance if you like. |
| Advance: required | দোকান :amount অগ্রিম চায়। | Dokan :amount advance chay. | The shop asks for :amount in advance. |
| Prepaid | ডেলিভারির আগে পুরো টাকা দিতে হবে। | Delivery er age puro taka dite hobe. | The full amount is paid before delivery. |
| How to pay | পেমেন্ট করার নিয়ম: *(merchant's words)* | Payment korar niyom: *(…)* | How to pay: *(…)* |
| How to pay, not set | কীভাবে পেমেন্ট করবেন, দোকান আপনাকে জানাবে। | Kivabe payment korben, dokan apnake janabe. | The shop will tell you how to pay. |
| Ask for the yes | সব ঠিক থাকলে "নিশ্চিত করছি" চাপুন বা "হ্যাঁ" লিখুন। কিছু বদলাতে চাইলে লিখে জানান। | Shob thik thakle "Confirm korchi" chapun ba "ha" likhun. Kichu bodlate chaile likhe janan. | If everything is right, press "Confirm" or write "yes". To change something, write what. |
| Buttons | নিশ্চিত করছি / বদলাতে চাই | Confirm korchi / Bodlate chai | Confirm / Change |
| After "Change" | কী বদলাতে চান, লিখুন। | Ki bodlate chan, likhun. | What would you like to change? |
| Price answer, last line | অর্ডার করতে চাইলে আপনার নাম, ফোন নম্বর ও ঠিকানা দিন। | Order korte chaile apnar nam, phone number ar thikana din. | To order, please send your name, phone number and address. |
| Order received | আপনার অর্ডার পেয়েছি। অর্ডার নম্বর #:order। দোকান দেখে নিশ্চিত করবে। | Apnar order peyechi. Order number #:order. Dokan dekhe confirm korbe. | We have your order. Order number #:order. The shop will check and confirm it. |
| Total is known now | অর্ডার #:order: ডেলিভারি :delivery, মোট :total। | Order #:order: delivery :delivery, mot :total. | Order #:order: delivery :delivery, total :total. |
| Status: pending | অর্ডার #:order দোকান এখনো নিশ্চিত করেনি। | Order #:order dokan ekhono confirm koreni. | The shop has not confirmed order #:order yet. |
| Approved; also status | দোকান আপনার অর্ডার #:order নিশ্চিত করেছে। | Dokan apnar order #:order confirm koreche. | The shop has confirmed your order #:order. |
| Cancelled; also status | আপনার অর্ডার #:order বাতিল হয়েছে। | Apnar order #:order cancel hoyeche. | Your order #:order has been cancelled. |
| Ask before cancelling | অর্ডার #:order বাতিল করবেন? | Order #:order cancel korben? | Do you want to cancel order #:order? |
| Its buttons | হ্যাঁ, বাতিল / না, থাক | Ha, cancel / Na, thak | Yes, cancel / No, keep it |

A claim gets the existing text ("The shop will check your payment itself and tell you"). When an approved order is asked about ("when does it come?"), the status is sent and the question goes to the shop. If the chat has no order, only the question goes to the shop.

## 7. Batches

Tests first, then code, then both databases, the v1 suite and the type check. "Same moment" tests use two real processes, as in `SameMomentTest`. The person's way is built before the AI's, so that it is proven to work alone. Files in *italics* are small changes. Batches above 5 files are marked; each can be reviewed in the two halves given.

| Batch | Files | Criteria | Tests |
|---|---|---|---|
| **B1 Amounts** | migration; `OrderAmounts` (replaces `OrderPricingCalculator`); `PhoneNormalizer`; `ShopPolicySettings` with *`AdvanceRule`*; `SetupStatus` with *`PaymentForm.vue`* | base for 10, 14, 17 | `OrderAmountsTest`: not set, free delivery, advance above total, prepaid, decimals. `ShopSetupTest`, `SetupStatusTest` |
| **B2 Draft, quote, order by a person** (7 files: first draft and quote, then acceptance and requests) | `OrderLock`, `OrderDrafts`, `OrderQuotes`; `QuoteText` with `OrderTexts`, `OrderAcceptance`, `ChatOrderController` | 07, 10, 13, 23, 24; services for 03–06, 08, 30 | `PersonOrderTest`: no AI key, from form to order, all requests over HTTP. `QuoteTextTest`: longest quote in three languages below 2,000 characters. `SameMomentOrderTest`: price change in both orders |
| **B3 Approval and payment** | `OrderApproval` (with the charge), `OrderCancellationService`, `PaymentService`, `OrderController`, `OrderWarnings` | 11, 12, 14, 15, 16, 17, 18, 28 | `OrderApprovalTest`: no yes, not set, total not `SENT`, three advance rules. `PaymentAmountTest`: none, zero, less, equal, more, parts. `SameMomentApprovalTest`: 15 and 18. `LowStockWarningTest` |
| **B4 Buttons** | `OutgoingMessage`, `MessengerSender`, `DeliverySender`, `MessengerWebhook`, `InboundEvent` with *`CustomerConversations`* | button part of 01, 05, 06 | `MessengerButtonTest`: request to the Meta stand-in, press by signed webhook, foreign or invented payload. Events stored before the update can still be read |
| **B5 Ordering by AI** (about 10 files: first tools, then replies) | `SetOrderItem`, `SetOrderDetail`, `QuoteOrder`, `AcceptQuote`; `OrderReplies`, `ServerReplies`, `SalesTurnResponder`, `ShopFacts`, `SalesPrompt`, `ChangeWords`; small: *`KnownNumbers`*, *`RequestHumanHandoff`* (reason `wants_to_order` goes), *config* | 01, 02, 03, 04, 05, 06, 08, 09, 31 | `ChatOrderTest`: 01 from webhook to inbox, in three languages. `FalseOrderClaimTest`: 02. `OldQuoteTest`: 03, 04, 05, also skipped, failed and unknown sending. `YesButTest`: 09, also when the model wrongly accepts. `SameMomentYesTest`: 06, 08. `OrderProcessDeathTest` |
| **B6 Change, cancel, status** | `StartOrderChange`, `CancelPendingOrder`, *`OrderAcceptance`*, *`OrderReplies`*, *config* | 25, 26, 27, 30 | `OrderChangeTest`, `CustomerCancelTest`, `OrderStatusTest`, `OrderReportFactsTest`; `SameMomentChangeTest`: 26 |
| **B7 Claims** | `PaymentClaims`, *`CustomerConversations`*, `SubmitPaymentProof`, `FetchClaimImageJob`, `PaymentClaimController` | 19, 20, 21, 22 | `PaymentClaimTest`: with AI and with a person. `ClaimImageTest`: foreign host, redirect, too large, no image, expired, member of another shop |
| **B8 Screens** | `OrdersPage.vue`, `OrderDetail.vue`, `ChatOrderForm.vue`, `ClaimList.vue`, *`ChatSummary`* with *`ConversationThread.vue`* | 13, 19, 28, 29; what the merchant sees in 01, 08, 10, 11, 14, 22, 24, 26 | Chromium at 360 and 1280 px, `TypeCheckTest`. `PendingOrderAgeTest`: weeks later, after the real scheduler ran |
| **B9 Close** | language cases, removal of slots and `conversation_mode` (mechanical, many files), report | evidence for 09 and 31 | Whole suite; opt-in run with a real model: orders, "yes, but", totals, changes. False statements counted as in R3 |

**Screens** only have to work: list of orders (pending first, with age and warnings), one order with its actions, the order form in the chat, a button on a message to mark it as a payment. Rules stay on the server, so R8 can replace all of it.

**Existing tests that change because the rule changed:** `OrderAndPaymentLifecycleTest` (orders without a quote, blocked approval, claim on a cancelled order), `AdvanceRuleTest`, `SetupStatusTest`, `RejectedChangeAuditTest`, `ReleaseGateArchitectureAndParityTest`, `AiTopicTest` and the evaluation cases `order_wish`, `order_status`, `sum`. Each change is named in the report.

AC-R4-10 closes a release blocker; with AC-R3-06 done, it also closes AC-R1-05.

## 8. Questions for Topu

| # | Question | Recommendation |
|---|---|---|
| 1 | Are the texts in §6 right? | Read them aloud once; change any word |
| 2 | An advance can be asked for, but the shop cannot say **how** to pay. Add one free text "How to pay"? It is sent word for word, like the refund rules | **Yes.** Without it the advance setting is of no use |
| 3 | "Ask" and "Required" both do not block. What is the difference then? | Only the wording to the customer, and for "Required" a clear warning "advance not paid" before approval |
| 4 | Tell the customer when the shop approves or cancels? | **Yes**, automatically. The reason for a cancellation is not sent, because it may be internal |
| 5 | The COD fee was never set. Today the order counts it as 0 | Treat it like the delivery charge: "not set", and the merchant fills it in |
| 6 | A customer wants a product without a price | No order for it until the price is entered. The shop is asked; other products can be ordered |
| 7 | The total became known, but 24 hours have passed and Messenger no longer allows a message | The member may write "told by phone" and then approve. Otherwise the order is stuck |
| 8 | Orders by phone, without any chat? | Not in R4. An order belongs to a chat |
| 9 | May a person give a discount on one order? | Not in R4: no criterion asks for it. The amount field stays 0 |
| 10 | How long are payment screenshots kept? | As long as the order, visible only to the shop's team. A time limit can follow later |

If there is no answer, the recommendation is built for 3 to 9. **1 and 2 are needed before a real customer sees R4**; 10 before the first real merchant.

## 9. For the Reviewer to confirm

These go beyond ADR 0010 or read it in a certain way:
1. `updateOrderDraft` becomes two tools, and `startOrderChange` is new (§3.7). Alternative: optional fields in `InputRules`, which changes the tool core.
2. A quote without contact details as a price answer (§3.2).
3. The second net against a misread typed yes (§3.6). ADR 0010 rejected word lists for finding a yes; this one only stops.
4. Claims are found when the message arrives, not by a tool of the AI (§3.11).
5. Total "told in another way" counts for approval (question 7). ADR 0010 §3.8 says "sent".
6. A payment on a cancelled order can be verified, so that received money is on record. The order stays cancelled. Today this is refused.
7. The order number is the ID in the database. It is simple, but shows how many orders the whole platform has.
8. `POST /orders` without a quote is removed.

## 10. Risks

| Risk | Answer |
|---|---|
| The model picks the wrong area ("Mirpur" → "Outside Dhaka") or product | The quote names both; the customer and then a person check. Counted in B9 |
| The model takes a change for a new order | The quote says "separate new order"; the merchant sees both |
| The model hears a yes that was none | Net in §3.6, order only `PENDING`, the yes is shown beside the order |
| The net stops a real yes too often | The quote comes again with the button. Counted in B9 |
| Clocks of server and Meta differ | A very quick typed yes may get the quote again. A button does not depend on it |
| An image is no payment | It is only a claim, marked "not checked". A person removes it |
| Pictures from outside: false address, harmful file, expired link | Rules in §3.11; expired is shown, not hidden |
| Meta's rules for quick replies, webhook form and picture hosts are known only from search results; its documentation was not reachable during design | Read it before B4 and B7; try with a real page before a merchant uses it |
| Reading prices under lock works only for stored products | External sources cannot be chosen before R7. R7 must refresh **before** the lock |
| Name, phone and address go to the merchant's AI provider | They already do, in the chat. They are not written into `tool_calls`, the log or the audit |
| `test-sales` holds an older v2 database | It already has to be made new because of R3 |
| R4 is large | Nine batches. After B3 a person can do everything over HTTP, after B5 the AI too; the screens for it come in B8 |
