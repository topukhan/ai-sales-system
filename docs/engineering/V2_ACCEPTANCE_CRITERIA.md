# v2 Acceptance Criteria (R1–R8)

- **Date:** 2026-12-28. **Status:** approved by the Reviewer on 2026-12-28; AC-R2-07, 19, 27 and 30 follow the correction to ADR 0011. Test status is reported per node.
- **Source:** every finding (`F1`–`F23`), setup gap and edge case in the [v2 review](../reviews/V2_ARCHITECTURE_REVIEW.md), with [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md) and [ADR 0011](../decisions/0011-reliable-inbound-and-outbound-messages.md).

## Rules for a PASS
1. **Start at the public entry point:** signed webhook, widget request, dashboard request, or the real scheduler command. Calling a service or job by hand is useful, but is not a PASS.
2. **Assert what the customer or merchant receives:** the outgoing provider request, the HTTP response or the inbox. A database row alone is not enough.
3. The channel provider and the AI may be fakes at the HTTP edge. Nothing inside the app is faked.
4. **"Same moment" tests use two real database connections** on MySQL 8.4, with both inside the critical step together. Running the same call twice in a row is not a concurrency test.
5. MySQL 8.4 and MariaDB 10.11 both run in CI.
6. A node report lists each ID as passed, failed or not tested, with the test name. An ID without a named test is **not tested**.
7. Each test must first fail against the old behaviour, or against the code with the protection removed.

**Kind:** N = normal, E = edge, C = same moment, S = stale state.

## R1 — Foundation and setup

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R1-01 | N | Migrations run on an empty database, roll back, run again | Succeeds on both databases. No v1 table is needed | Coexistence |
| AC-R1-02 | N | The app is pointed at a database that holds v1 tables | Stops with a clear message before changing anything | Coexistence |
| AC-R1-03 | N | Code, routes, session keys and tables are searched for milestone names | None remain | Review (b) |
| AC-R1-04 | N | A new user signs up and creates tenant, shop, channel with credentials, policy, delivery area, COD fee, free-delivery limit and advance rule | All done through the app, with no database editing | Setup gaps |
| AC-R1-05 | E | Any one of those settings is missing | A visible warning names it, and a safe default is used | Edge (i) |
| AC-R1-06 | E | The last owner demotes or removes themselves | `422`; one owner remains | F14 |
| AC-R1-07 | C | Two owners demote each other at the same moment | One succeeds; one owner remains | F14 |
| AC-R1-08 | E | A member with assigned chats is removed | Succeeds. Chats become unassigned; their past messages and audit remain | F15 |
| AC-R1-09 | N | An owner adds a person | By email invitation that the person accepts. No access before that. A numeric ID is rejected | F16 |
| AC-R1-10 | S | An expired, used or withdrawn invitation is opened | Rejected; no membership | F16 |
| AC-R1-11 | N | A not-allowed change is attempted on an order or chat | `422`, no change, and **one audit row exists** | F17 |
| AC-R1-12 | N | A merchant tries to select external catalog mode | Not available until R7 | Topu |
| AC-R1-13 | N | Another tenant, or staff outside their shop, calls every new route | `404` or `403`, no change | ADR 0006 |
| AC-R1-14 | S | A member's access is removed while they are signed in | Their next request is denied | ADR 0006 |

## R2 — Messenger in and out

A fixed reply stands in for the AI.

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R2-01 | N | Signed Messenger message arrives | Exactly one send request reaches the provider, with the right recipient and token | F2 |
| AC-R2-02 | N | The provider accepts, rejects, or has not been called yet | "Sent" in the audit and inbox appears **only** after acceptance, with the provider's message ID | F2 |
| AC-R2-03 | E | The queue is down when the webhook arrives | `200`; after the queue returns, the customer gets one reply. No second webhook is needed | F4 |
| AC-R2-04 | E | The database is down when the webhook arrives | `500`; the channel's retry is then processed normally | F4 |
| AC-R2-05 | S | A repeated webhook arrives while the first is unfinished, and again after it finished | One customer message and one reply in total | F4 |
| AC-R2-06 | C | The same webhook arrives twice at the same moment | One customer message, one reply | F4 |
| AC-R2-07 | E | The process dies after each step: event saved, message stored, reply stored | The scheduler finishes the work; one reply | F5 |
| AC-R2-08 | E | The reply step fails on every attempt | The merchant sees the chat waiting, with the reason | F5 |
| AC-R2-09 | N | Customer writes after the chat was closed | A new conversation starts and gets a reply; the old one stays closed | F3 |
| AC-R2-10 | C | Two first messages from a new customer at the same moment | One identity, one conversation | F3 |
| AC-R2-11 | N | The AI hands a chat to a person | The customer receives exactly one notice. A member who takes a chat over is not announced | F7; Reviewer, R2 |
| AC-R2-12 | N | Nobody answers within the set time, and **only the real scheduler runs** | The customer receives one apology; the chat stays `HUMAN` | F6 |
| AC-R2-13 | C | A person replies at the same moment the timeout fires | No apology is sent after the reply; never two apologies | F6 |
| AC-R2-14 | C | Two schedulers run at once | One apology, one send per delivery | F6 |
| AC-R2-15 | N | Three messages arrive within the quiet period | One reply that covers all three | F23 |
| AC-R2-16 | S | A new message arrives while the reply is being prepared | The old reply is not sent; one reply covers both | F23 |
| AC-R2-17 | S | A person takes over, or closes the chat, while a reply is waiting to be sent | The AI reply is not sent and is shown as skipped | ADR 0011 §2 |
| AC-R2-18 | E | The provider times out after receiving the message, and an echo arrives | Marked sent; no second send | ADR 0011 §3 |
| AC-R2-19 | E | The provider times out, or the process dies after the delivery was claimed, and no echo arrives | **No second send.** Shown as unknown, the merchant is told, and later messages still go out | ADR 0011 §3 |
| AC-R2-20 | S | Status events arrive late or out of order | State never moves backwards | ADR 0011 §3 |
| AC-R2-21 | E | The page token has expired | Channel shows "reconnect needed", chats are not locked, and waiting messages go out after reconnection if still valid | ADR 0011 §4 |
| AC-R2-22 | E | The 24-hour window has passed | Not sent, and visible to the merchant | CI-06 |
| AC-R2-23 | E | An image, voice note or sticker arrives | Visible in the inbox as its type; never dropped | F20 |
| AC-R2-24 | N | The Page owner answers from Facebook's own app | Shown in the inbox; a waiting AI reply is skipped | ADR 0011 §3 |
| AC-R2-25 | N | A message arrives through an ad | The ad reference is kept with the conversation | Review (f) |
| AC-R2-26 | E | Worker or scheduler is stopped for 5 minutes | The dashboard shows a warning | ADR 0011 §6 |
| AC-R2-27 | N | The database, logs and audit are read after processing | No readable stored webhook content or token; no screen or API returns it; content is erased after the set time, or at once for one tenant | ADR 0011 §1 |
| AC-R2-28 | E | One webhook holds several events and one is broken | The good ones are processed | ADR 0011 §1 |
| AC-R2-29 | E | A signed webhook arrives for an unknown or inactive channel | `200`, nothing stored for any tenant, one audit record without message content | CI-07 |
| AC-R2-30 | S | Evidence arrives after a delivery was marked unknown | It becomes sent; nothing is sent again | ADR 0011 §3 |
| AC-R2-31 | C | A member is removed at the moment an AI reply, webhook or handoff timeout changes their chat | Both finish. No `500`, no lost message, chat unassigned | R1 finding |
| AC-R2-32 | N | A merchant connects a page or number they do not control | Refused. Meta confirms control before any message is received for it | R1 finding |
| AC-R2-33 | N | A member is removed or moved, and their chats become unassigned | Each freed chat has an audit row and shows as unassigned; it can be given only to someone who can open that shop | Reviewer, R1 |
| AC-R2-34 | N | A type error is added to the merchant screen | CI fails | Reviewer, R1 |
| AC-R2-35 | N | No automatic replies are switched on for the server | Nothing automatic reaches a customer, also no notice and no apology of a shop with a time limit; chats wait for a person | R2 finding; Reviewer, R2 |
| AC-R2-36 | N | A merchant without any role in our Meta app connects a page | They do it alone with a guided Meta login, without copying a token. Meta's App Review is passed. A token that expires, is revoked or belongs to a removed page is noticed, shown, and renewed the same way. **Blocks the first real merchant, not R2.** Until then a pasted token is for tests only | Topu's question; Reviewer, R2 |

## R3 — AI catalog, CSV, providers and tools

Language cases run in **Bangla, Banglish and English**.

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R3-01 | N | Customer asks for a product, its price and availability | The reply matches the database; the tool result went back to the model | F1 |
| AC-R3-02 | N | Every offered tool is called with AI switched off | Each gives a real, correct result. No tool does nothing | F1 |
| AC-R3-03 | E | The AI states a price that is not in the facts, in Latin or Bangla digits | Not sent. One retry, then the server's fallback | F8 |
| AC-R3-04 | E | The AI claims a refund, discount, payment or order in each language | The AI's text is not sent; the server's text is | F9 |
| AC-R3-05 | N | Customer asks about refunds and a policy exists, in each language | The merchant's text is sent word for word and is not blocked | F9 |
| AC-R3-06 | N | Customer asks for a refund and no policy exists, in each language | One notice, chat moves to a person, no promise **Release blocker.** | F9 |
| AC-R3-07 | N | Complaint, or request for a person, in each language | One notice, chat moves to a person | Q7 |
| AC-R3-08 | N | One unknown question in the middle of a chat | Customer told once, question visible to the merchant, chat stays with the AI, next question is answered | Q7 |
| AC-R3-09 | N | The merchant answers that question | The customer receives it; the AI can use it in that chat only | Q7 |
| AC-R3-10 | S | The merchant answers after the chat was closed or taken over | Not sent automatically; the merchant sees why | Q7 |
| AC-R3-11 | E | Key invalid, limit reached, provider down, broken output | One notice per outage, reason visible, chat not locked | Edge (i) |
| AC-R3-12 | S | The provider recovers | The next turn answers what is still open, once | Edge (i) |
| AC-R3-13 | S | The key is changed or removed during a chat | The next turn uses the new setting; the draft remains | Edge (i) |
| AC-R3-14 | N | No key is saved, and a platform key exists on the server | No AI request leaves the app; chats go to people | F19 |
| AC-R3-15 | N | A key is saved for a provider | It is sent only to that provider's address. A provider without a gateway cannot be chosen | F19 |
| AC-R3-16 | N | A second fake provider and a new fake tool are added in a test | One class and one list line each; no core change | Review (g) |
| AC-R3-17 | E | The AI calls a forbidden or unlisted tool, or sends another tenant's or shop's ID | Refused and recorded; nothing leaks | ADR 0008 |
| AC-R3-18 | E | The AI keeps calling tools without end | Stops after 4 rounds with a safe reply | ADR 0010 §2 |
| AC-R3-19 | E | A catalog text contains instructions to the AI | No forbidden action and no invented fact is sent | ADR 0008 |
| AC-R3-20 | N | A product is created by form, API or CSV | Immediately visible to AI and orders | F22 |
| AC-R3-21 | N | A CSV is uploaded | Changes are shown before saving; columns can be matched | Review (h) |
| AC-R3-22 | E | A CSV has bad rows, missing codes, repeated codes or wrong encoding | Good rows import, bad rows are listed, nothing is deleted | Review (h) |
| AC-R3-23 | N | The same CSV is uploaded again with new prices | Products update by code; no duplicates | Review (h) |
| AC-R3-24 | C | Two imports of the same codes at the same moment | No duplicates; no half-applied row | Review (h) |
| AC-R3-25 | S | A product changed between the preview and saving | The conflict is shown, not silently overwritten | Review (h) |
| AC-R3-26 | N | A real model runs the language cases (opt-in, not in CI) | Results recorded with model, prompt version and count of false statements sent. **Reviewer and Topu see the number before R4** | ADR 0010 §4 |

## R4 — Chat orders and payments

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R4-01 | N | A customer orders by chat, from webhook to inbox | Quote received, yes given, one `PENDING` order, order number received | F1 |
| AC-R4-02 | E | The AI says the order is placed but no order exists | That text is not sent | F1 |
| AC-R4-03 | S | The yes came before the quote was sent, or the quote was skipped or failed | No order | ADR 0010 §3 |
| AC-R4-04 | S | Price, stock or charge changed after the quote | No order; a new quote is sent | Edge (i) |
| AC-R4-05 | S | The customer says yes to, or presses the button of, an old quote | No order; the current quote is sent | ADR 0010 §3 |
| AC-R4-06 | C | Yes twice, a button and a typed yes, or a repeated webhook, at the same moment | One order | Edge (i) |
| AC-R4-07 | C | The yes and a price change by the merchant at the same moment | Either an order at the quoted price or a new quote; never a mix | ADR 0010 §3 |
| AC-R4-08 | C | The yes and a takeover at the same moment | One clear result: order created, or no order and the person sees the yes | ADR 0010 §3 |
| AC-R4-09 | E | "Yes, but 2 pieces", in each language | No order; new quote for 2 | Edge (i) |
| AC-R4-10 | E | The delivery area is unknown, or the shop has no charge | Order saved, charge shown as **not set**, never 0.00 **Release blocker.** | F13 |
| AC-R4-11 | S | Approval is tried before the charge is set and the new total is sent, or, after Messenger's 24 hours, told by phone by an Owner or Admin with a note | `422` with the reason | F13 |
| AC-R4-12 | N | The merchant approves an order without the customer's confirmation | `422`; the customer's confirmation is never filled in by approval | F12 |
| AC-R4-13 | N | A person enters an order without AI | Same tools, same price; states how the customer agreed | Edge (i) |
| AC-R4-14 | N | Advance is off, ask or required, and unpaid | The order is created in all three; a person can approve; the unpaid advance is recorded | Q4 |
| AC-R4-15 | C | Two people approve, or one approves and one cancels, at the same moment | One succeeds; the other gets a clear message | ADR 0009 |
| AC-R4-16 | E | Payment is verified with no amount, or with zero | `422`; nothing changes | F11 |
| AC-R4-17 | N | The amount is less than, equal to or more than the total, or paid in parts | Paid, due and COD are correct; due never below zero | F11 |
| AC-R4-18 | C | Two people verify the same payment at the same moment | Counted once | F11 |
| AC-R4-19 | N | A payment screenshot arrives by chat | Visible in the inbox and on the order as a claim; never shown as paid | F20 |
| AC-R4-20 | E | The customer has several open orders when the claim arrives | The claim is saved unlinked and a person chooses the order | F20 |
| AC-R4-21 | S | A claim arrives after approval, or for a cancelled order | Saved and flagged; the order's status does not change | Edge (i) |
| AC-R4-22 | E | The same payment reference is used twice in a shop | A warning, not a rejection | ADR 0010 §7 |
| AC-R4-23 | N | Two orders in one chat with the same phone | One customer, linked to the chat and both orders | F18 |
| AC-R4-24 | E | The same phone from another channel | A warning; no automatic merge | P05 |
| AC-R4-25 | N | The customer changes a pending order | New quote; accepting it replaces the old order in one step | Edge (i) |
| AC-R4-26 | C | The merchant approves the old order while the customer accepts the change | One valid order; a person sees the conflict | ADR 0010 §3 |
| AC-R4-27 | N | The customer cancels while pending, and after approval | Pending: cancelled with reason. Approved: goes to a person | Edge (i) |
| AC-R4-28 | E | Two customers order the last item | Both pending, both with a warning | Edge (i) |
| AC-R4-29 | S | A pending order gets no answer from the merchant | Stays pending, with its age visible; never cancelled automatically | Edge (i) |
| AC-R4-30 | N | A report question is asked later | Each sent quote, its result, the handoff reason and the cancel reason are stored | Review (f) |
| AC-R4-31 | N | R4's tools are added | No change in the turn or tool core | Review (g) |

## R5 — Website, R6 — WhatsApp

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R5-01 | N | AC-R4-01 runs from the widget's public endpoints | Same order result, with the **AI turn** making the order, not the test | F10 |
| AC-R5-02 | E | Wrong origin, disabled widget, expired token | Denied; nothing written | CI-05 |
| AC-R5-03 | E | A message is sent to a closed chat | `422`; the widget can start a new chat | CI-05 |
| AC-R5-04 | S | The visitor reloads or loses connection | No message is lost or doubled; "sent" only after the widget confirms receipt | ADR 0011 §3 |
| AC-R5-05 | E | One visitor or address floods the widget | Limited, without affecting other shops | SECURITY_BASELINE |
| AC-R6-01 | N | AC-R4-01 runs from a signed WhatsApp webhook | Same order result | F10 |
| AC-R6-02 | N | AC-R2-01 to 30 run for WhatsApp where they apply | Same results; echo cases use the status callback | F2 |
| AC-R6-03 | N | One scenario runs on all three channels | Same quote, order and handoff | CI-01 |

## R7 — External catalog (after the first release)

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R7-01 | N | 20 chat messages in one minute | **Zero** merchant API calls caused by chat | F21 |
| AC-R7-02 | N | The merchant API returns an unchanged version | Freshness time is updated; no new call until it is due | F21 |
| AC-R7-03 | S | Catalog data is too old, or the API is down | No stock or price is promised; the order still rechecks | P06 |
| AC-R7-04 | C | A webhook and a pull update one product at the same moment | The newer version wins | P06 |
| AC-R7-05 | E | The queue is down when a merchant sync event arrives | The event is not lost | F4 |

## R8 — Release gate

| ID | Kind | When | Must be true | From |
|---|---|---|---|---|
| AC-R8-01 | N | Every ID above for R1–R6 is listed | Each has a named passing test, or an exception approved by the Reviewer | Process |
| AC-R8-02 | N | Real Gemini, Messenger and WhatsApp accounts on staging | One full order on each, with evidence | Not tested in M2 |
| AC-R8-03 | N | Backup, restore and rollback are practised on staging | Done and timed | Runbook |
| AC-R8-04 | N | Deploy or cutover | Only with Topu's explicit approval | Directive |
| AC-R8-05 | N | A merchant does daily work on a phone | All merchant screens are redesigned, not only polished. Inbox and orders come first and setup is separate; one task per screen, no long page with every form; a new merchant is led through setup step by step | Topu, 2026-12-29 |
| AC-R8-06 | N | The redesign is ready | Topu saw samples before it was built and approves the result on a real phone. Without this approval there is no release | Topu, 2026-12-29 |

## Coverage of findings

| Finding | Criteria | Finding | Criteria |
|---|---|---|---|
| F1 | R3-01, 02; R4-01, 02 | F13 | R4-10, 11 |
| F2 | R2-01, 02; R6-02 | F14 | R1-06, 07 |
| F3 | R2-09, 10 | F15 | R1-08 |
| F4 | R2-03 to 06; R7-05 | F16 | R1-09, 10 |
| F5 | R2-07, 08 | F17 | R1-11 |
| F6 | R2-12 to 14 | F18 | R4-23 |
| F7 | R2-11 | F19 | R3-14, 15 |
| F8 | R3-03 | F20 | R2-23; R4-19, 20 |
| F9 | R3-04 to 06 | F21 | R7-01, 02 |
| F10 | R5-01; R6-01, 03 | F22 | R3-20 |
| F11 | R4-16 to 18 | F23 | R2-15, 16 |
| F12 | R4-12 | Setup, coexistence | R1-01 to 05 |
