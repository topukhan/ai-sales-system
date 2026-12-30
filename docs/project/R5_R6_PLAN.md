# R5 + R6 plan: website chat and WhatsApp

- **Date:** 2026-12-30. **Status:** plan for the Reviewer. No code exists. Writing code needs a separate authorization, for R5 and for R6 each.
- **Read from the code at** `83cccf6` (`r4/chat-orders`). Nothing was run for this plan.
- **Scope:** AC-R5-01 to 05, AC-R6-01 to 03, the website Confirm button, and the R4 residuals.

## 1. Goal and rules
A customer orders in the shop's website chat, and later on WhatsApp, with the same AI turn, quote, order and handoff as on Messenger.

1. **Website first.** W batches and A batches have their own commits, reviews and criteria. No W batch waits for Meta, a phone number or a template.
2. A channel only carries messages. No price, order or claim rule in a widget, sender or controller.
3. The R4 guards stay: the customer's yes, then a person's approval. Their tests stay green, and CI is not weakened (MySQL 8.4, MariaDB 10.11, v1 suite, type check).
4. No merge to `main`, no production, no deploy.
5. Few settings: allowed website addresses, on/off, name. The rest is fixed in code or existing server config.

## 2. What exists

Paths are below `platform/`.

| Part | Where | Use |
|---|---|---|
| Channel types `website`, `messenger`, `whatsapp` | `app/Domain/Channels/Models/Channel.php`, `ShopChannels`, `ChannelController`, `ChannelForm.vue` | As is. A website is confirmed at once. Its ID is free text today; the server must make it |
| Save first, then queue; duplicates; chat lookup | `app/Application/Channels/Inbound/` (`InboundWebhooks`, `InboundEventProcessor`, `CustomerConversations`) | Both channels, unchanged core |
| Turn, tools, quote, order, presses | `Conversations/Turns/`, `Ai/PressReplies.php`, `Orders/` (in `app/Application/`) | Unchanged |
| Outbox and delivery states | `app/Application/Deliveries/` | Website: a new way to prove "sent". WhatsApp: a second sender |
| Buttons | `OrderQuotes::buttons()` stores them in `messages.metadata.quick_replies`; `QuoteButton`, `CancelButton` read them back | Both channels |
| WhatsApp webhook: address, signature, reading | `routes/merchant.php`, `VerifyMetaWebhookSignature`, `WhatsAppWebhook` | Exists. No button presses, no usernames, "sent" and "failed" ignored |
| Requests to Meta | `app/Infrastructure/Meta/MetaGraph.php`, `MetaErrors`, `MetaAttachment` | WhatsApp uses them |

**From v1** ([SALVAGE_INVENTORY](SALVAGE_INVENTORY.md)):
- **Reuse:** the address rules of `Widget::normalizeOrigin()` and `originAllowed()`, the idea of `WidgetCors` (answer only an allowed origin, no cookies), the two-layer limits in `AppServiceProvider` and `config/rate_limits.php`, `textContent` in `public/widget.js`, and the test cases of `tests/Feature/Widget*Test.php` (20).
- **Not reused:** `PublicWidgetController`. It calls the AI inside the request, and lets the browser create and confirm orders. `public/widget.js` stays for v1; v2 gets its own file.

**Gaps found in the code:**
1. `Channel::SENDS` has only `messenger`, so a website reply stays "not sent" for ever. A typed yes is refused (`OrderAcceptance::wasSentBefore`).
2. `DeliveryCheck::refusal()` lets every website reply through, even after a person took over.
3. No trusted proxy is configured. Behind a proxy all visitors would share one address, and one limit.
4. `WhatsAppWebhook` drops a message without `from`. Meta now leaves it out for some customers (§4.1).

## 3. Website (R5)

### 3.1 Tables
One small migration:
- `channel_identities.expires_at`, for the visitor's token.
- `orders.total_agreed_message_id`, with a tenant-safe foreign key like `total_message_id`.
- Remove `conversations.visitor_token_hash` and `visitor_token_expires_at`: no code in v2 uses them. One isolation test names them and changes with it.

Allowed addresses go into the existing `channels.config_json`. No widget table.

### 3.2 Endpoints
`/widget/{publicId}/…`, without session and cookies, outside the `web` group like `/webhooks`.

| Request | Does |
|---|---|
| `POST /sessions` | New visitor. Returns a random token (256 bit). Called with the first message, so opening the chat box creates nothing |
| `POST /messages` | `client_id`, `text` (up to 4,000) or `button`, and `seen_through`. Saves, answers `202` |
| `GET /messages?after=` | New messages of this visitor's chat, and its state |
| `POST /seen` | "The widget has shown everything up to this ID" |

- **Token:** in the `Authorization` header, never in the address. Only its SHA-256 is stored, as `channel_identities.external_user_id`. One token is one visitor at one channel. The page keeps it in `localStorage`. Lifetime: the existing `VISITOR_TOKEN_TTL_DAYS`, 30 days.
- **Sending in:** the message becomes an `InboundEvent` and goes through `InboundWebhooks`, so queue down, retry, encryption and turn work as for Messenger. Its key is a hash of visitor and `client_id`: the same one sent twice is one message, and two visitors cannot collide.
- **Polling**, not websockets: every 3 seconds while open, slower when idle, stopped when hidden. It needs no new service.

### 3.3 "Sent" on the website
1. `GET /messages` locks the chat, skips replies that are outdated (a person took over, a newer message), and returns the rest. This closes gap 2. The 24-hour rule does not apply.
2. The widget shows them and calls `/seen`. Only then `DeliveryResults::proven()` makes them `SENT`. The next message also carries `seen_through`, so a fast typed "yes" is not refused.
3. A lost answer: the widget asks again from its last ID and ignores IDs it has. Nothing is lost or doubled.
4. The inbox says "Waiting until the customer opens the chat", not "Not sent yet".

### 3.4 Closed chat
`POST /messages` answers `422`. The widget offers "Start a new chat", which gets a new token. If the chat closes after the message was accepted, `lockOpenOne` puts it into a new chat of the same visitor, and the widget shows that one.

### 3.5 Confirm button
- **Quote:** the widget shows the stored buttons under the newest message. A press sends only the payload; the server takes the text from the button it stored. Then `PressReplies` as today: same checks, one order.
- **Total filled in later** (Topu, 2026-12-30): the total message gets a **Confirm** button, on websites only. The payload names order and total message.
  - The press counts only in the same chat, from this visitor, for a pending order whose current total message it is.
  - It stores `total_agreed_message_id`, works without AI and starts no AI turn.
  - `OrderApproval` then accepts the total. The person's approval is still needed. The press never confirms the order.
  - The note by an Owner or Admin stays as the fallback only.

### 3.6 Security
| Point | Rule |
|---|---|
| Origin | Exact match with the shop's list on every request. Missing or wrong: `403`, nothing written. `https` only, except `localhost` on a test server |
| What Origin is worth | It stops other websites. It does not stop a script that fakes it. Limits and the token do the rest |
| Tenant and shop | From the active channel only; `tenant_id` in a request is ignored. Another channel's token: `404` |
| Off or unknown widget | `403` / `404`, nothing written |
| Limits | New visitors per address; messages and polling **per token**, with a wider limit per address, because mobile customers often share one; and a total per widget, so other shops are unaffected. The numbers extend `config/rate_limits.php` |
| Proxy | Trusted proxies from one server setting, empty by default. The person who deploys must fill it |
| Page of the shop | Text only, no HTML. Shadow DOM keeps the styles apart. The public ID is no secret |
| Left over | Other scripts on the shop's page can read the token, so that one chat |

## 4. WhatsApp (R6)

### 4.1 Meta's rules
Read on developers.facebook.com on 2026-12-30, through a tool that summarises pages. **Read each again at the start of its batch.** Everything in the table and under "Not confirmed" is an assumption until then; no batch is accepted on an unchecked one.

| Rule | Effect here |
|---|---|
| 24 hours from the customer's last message; later only approved templates ([send](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages)) | `DeliveryCheck` has this already |
| The answer to a send means "accepted", not delivered. Order of arrival is not guaranteed (same page) | A later "failed" must count, §4.3 |
| `biz_opaque_callback_data` comes back in statuses: `sent`, `delivered`, `read`, `failed` ([status](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/status)) | Our proof for unclear sends |
| Up to 3 buttons, titles up to 20 characters, text up to 1,024 ([buttons](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/interactive-reply-buttons-messages)) | Our quote may be up to 2,000, §4.3 |
| Customers with a username may have no phone number in the webhook; `from_user_id` is always there ([IDs](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids)) | Use that ID for the customer |
| Since 2026-10-01: 1,000 free replies per number and month, then paid. Without a payment method, later ones are not delivered ([pricing](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing)) | Owner must know, §7 |
| A number in use on WhatsApp must first be deleted there ([numbers](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/phone-numbers)). A business that uses the WhatsApp Business app may connect it by Embedded Signup ([start](https://developers.facebook.com/documentation/business-messaging/whatsapp/get-started)) | A separate number is simplest |
| Pictures: address valid 5 minutes, needs the token; the ID lasts 7 days ([media](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/media)) | Ask for the address when fetching |
| Webhooks are repeated for up to 7 days ([webhooks](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/overview)) | Duplicates are handled already |

**Not confirmed:** limits of Meta's test number (recipients, buttons); a token that never expires (the page is headed "permanent" but describes 60 days); the host of picture addresses; the exact permission for `subscribed_apps`; whether App Review is needed when merchants connect their own numbers; Bangla as a template language; prices for Bangladesh; an idempotency key for sending (none seen).

### 4.2 Connection
- The merchant enters phone number ID, WhatsApp account ID and token. The token is encrypted as today, the account ID goes into `config_json`. No new table.
- The server asks Meta whether the token reaches this number **in this account**, then subscribes the app to the account. Unproven numbers stay off (AC-R2-32).
- **One Meta app** for Messenger and WhatsApp. `MetaGraph` signs every request with `META_APP_SECRET`, so a second app would fail.
- WhatsApp webhooks get their own limiter: each reply brings several status reports. They share Messenger's today.

### 4.3 Sending and receiving
- `WhatsAppSender` implements `ChannelSender`. A small `ChannelSenders` picks the sender by type. `DeliverySender` does not change otherwise.
- **Customer ID:** `from_user_id`, else the phone number. Replies go to the same ID. The WhatsApp number is only shown to the merchant; it never links customers by itself (P05).
- **Buttons:** up to 1,024 characters with buttons. A longer quote goes as plain text and the customer types the yes. It is never cut.
- **A press** (`button_reply.id`) becomes `buttonPayload`. Only our own payload format counts.
- **Status with our reference** proves the send, like Messenger's echo. A send without an answer is still never repeated by itself.
- **"Failed" after "accepted"** makes the message failed, unless it was delivered or read. `DeliveryState` forbids that step today and ADR 0011 says a delivery never goes backwards, so **the ADR needs a short amendment, approved before A3**.
- **Errors:** 131047 window closed; 130429, 131056, 80007 later; 190 reconnect; 131042 payment method missing, said in plain words; 131000 and 131016 unclear, not repeated. Unknown numbers follow today's rule.

### 4.4 After 24 hours
Nothing free is sent. The existing way stays: an Owner or Admin tells the total by phone and writes it down. `OrderApproval` works by the window, not by Messenger, so it holds for WhatsApp too.

Templates are the optional batch A6: one kind, "order update" (total known, approved, cancelled), in Bangla and English, sent only when a person acts. No marketing, never by the AI. The first release does not need it.

## 5. Batches

Tests first. 3–5 files each without tests; W4 has 6 small ones. Each batch: full suites on both databases, v1 suite, type check, review, own commits.

### Website
| Batch | Files | Tests | Meets |
|---|---|---|---|
| **W1 R4 residuals** | `AssistantLoop`, `OrderQuotes`, `OrderReplies`, one rule for the waiting reason used by `TurnCommit`, `AiOutage`, `ConversationTurns`, `Handoffs`, `QuestionAnswers`, `DeliveryResults` (two commits if above 5 files) | Handoff and catalog outage in one round, in both orders: first shown to fail, then the handoff wins and no quote goes out. Unknown summary: not repeated by the next turn or `quoteOrder`; the merchant is told; a person can send it again | Residuals 2, 3 |
| **W2 Entrance** | migration, `WebsiteAddress` (origin rules), `ResolveWidget` (origin, channel, headers), `WidgetSessions`, routes with limits | v1's origin and abuse cases; wrong origin, off, expired and foreign token: nothing written; one visitor or address floods, another shop still works; proxy | AC-R5-02, 05 |
| **W3 Messages** | `WidgetController`, `WidgetInbox` (in), `WidgetMessages` (out, seen), `DeliveryCheck`, `DeliveryText` | AC-R4-01 from the public endpoints with the AI turn; same message twice and at the same moment; lost answer, reload; takeover before the fetch; closed chat; queue down | AC-R5-01, 03, server part of 04 |
| **W4 Confirm the total** | `TotalButton`, `TotalAgreement`, `OrderMessages`, `CustomerConversations`, `OrderApproval` with `OrderView` | Press, then approval; no press: `422`; old total, other chat, other shop, cancelled order; press twice; press and cancel at the same moment; Staff may approve after a press; Messenger unchanged | Owner decision of 2026-12-30 |
| **W5 The widget** | `public/chat-widget.js` (split if above 300 lines), a test page | In Chromium at 360 and 1280 px, against the real endpoints: order with Confirm, reload, connection lost, closed chat, buttons, Bangla text, a page with hostile styles | Rest of AC-R5-04 |
| **W6 Setup** | `ShopChannels`, `ChannelController`, `ChannelForm.vue`, `SetupStatus`, `ConnectionText` | Server makes the public ID; addresses checked; code to copy; Staff refused; a website-only shop is not told that a Messenger page is missing | Setup in the app |

W6 may move before W5. **R5 ends here:** report, review, owner's test on a real page. It is complete without any A batch.

**W1 passes only when:**
1. With `source_unavailable` and `handoff_requested` in one round, in either order, the chat goes to a person and no quote is sent or left open to send.
2. A summary whose delivery is `unknown` is not sent again by the AI's side alone (next turn, `quoteOrder`, unpriced product, retried turn). It goes again only for a person's act: a member's send, or the customer's own yes, typed (also with a question or "but"; sent by `OrderReplies`, so the new guard lets a yes of this turn through) or pressed on an older Confirm button (`OrderAcceptance`).
2a. An unknown summary sets `delivery_unknown`, also in a chat a person already handles. The chat keeps it until a person acts (a member writes or sends, also from outside our app (`OutsideAnswers`), gives the chat back to the AI, or closes it (`InboxActionService`)) or proof of delivery arrives. A later `delivery_failed` or `window_closed` does not replace it. Answering a different open question is not an act on the unknown summary, so the mark stays although that sends a member's message (`QuestionAnswers`). It wins over every other waiting reason, `question_open` too (the question stays in its own list). One rule in one place; no caller overwrites or clears it.
3. Each of the two has a test that fails without its change; R4's tests stay green unchanged.

### WhatsApp
| Batch | Files | Tests | Meets |
|---|---|---|---|
| **A1 Receive** | `WhatsAppWebhook`, `InboundEvent`, `EventKind`, limiter | Signed webhooks: text, picture, button, no phone number, statuses, foreign payload; stored older events can still be read | Inbound part of AC-R6-02 |
| **A2 Connect** | `WhatsAppNumbers`, `ShopChannels`, `ConnectionText`, `ChannelForm.vue` | Wrong token, number of another account, number used by another shop, Meta not reachable | Setup; AC-R2-32 for WhatsApp |
| **A3 Send** | `WhatsAppSender`, `ChannelSenders`, `MetaErrors`, `DeliverySender`, `Channel` | Request to the Meta stand-in, each error, window, unclear answer, long quote, both sender types side by side | Sending part of AC-R6-02 |
| **A4 Reports** | `ChannelEvidence`, `DeliveryResults`, `DeliveryState` | Reference proves an unknown send; failed after accepted; failed while `SENDING`, then our accepted answer: stays failed; reports in any order; AC-R4-01 from a signed webhook | AC-R6-01, rest of 02 |
| **A5 Pictures and three channels** | `MetaAttachment`, `ClaimImages` | Token goes only to Meta's hosts; expired; too large. One scenario on all three channels: same quote, order, handoff | AC-R6-03, AC-R4-19 |
| **A6 Templates (optional)** | Own short plan first | Not designed here | Only if Topu wants it |

**Order:** W1 → W2 → W3 → W4 → W5 and W6 → R5 closed → A1 → … → A5. A1 to A5 are built against a stand-in and need no account. Topu's account work can start any day; the real-number test comes last.

### Residuals of R4
| Residual | Where |
|---|---|
| Summary with `unknown` delivery sent twice | W1 |
| Handoff lost beside a catalog outage | W1 |
| Address without its area; city asked again (model runs 2–4) | Next real-model run after W3, with website cases. Fix only if it repeats. Needs the owner's AI key |
| Claim filter is a word list | Accepted; new wordings from real chats |
| A typed yes rests on the model | Accepted; the button is shown first, a person approves |

Outside this plan, still open: AC-R3-06, AC-R4-10 and AC-R2-36 as release questions, the real Messenger page test, the approval of the Banglish and English texts.

## 6. What Topu must provide

| What | When | Without it |
|---|---|---|
| Authorization for R5 code, and for the branch base (R4's line; `v2` is not moved without a yes) | Before W1 | Nothing starts |
| One website address for the test, and somebody who can paste one line of code there | End of R5 | A test page of ours is used; no proof on a real site |
| Test server with HTTPS, running queue and scheduler | End of R5 | No real test |
| AI key for the next model run | After W3 | The address findings stay open |
| Authorization for R6 code | After R5 | A batches wait |
| Meta business account and app, WhatsApp account, Meta's **test number** | Before the first real WhatsApp test | A1–A5 can still be built and tested against the stand-in |
| A separate phone number that can get an SMS or call and is not on WhatsApp; a display name; a payment method; business verification if Meta asks | Before the first merchant uses WhatsApp | WhatsApp stays off; website and Messenger are unaffected |

**No WhatsApp Business yet?** That blocks nothing now. The app on a phone is not needed. The account is made at Meta together with the app, and its test number is enough to begin.

## 7. Owner decisions (Topu, 2026-12-30: all as recommended)
1. WhatsApp starts without templates; after 24 hours a person phones the customer (A6 is not built for now).
2. Each merchant pays Meta directly, with their own account.
3. WhatsApp uses a separate number that is not on WhatsApp (an unused SIM is enough; it need not be new).
4. No picture upload in the website chat in the first version; the customer types the transaction number.
5. A website visitor keeps the chat for 30 days; the widget has "End chat".
6. A reply waits until the visitor opens the site again; no email or SMS.

**For the Reviewer:** the amendment of ADR 0011 (§4.3, written in the ADR as proposed); an `unknown` summary is never resent automatically.

## 8. Risks
| Risk | Answer |
|---|---|
| Fake visitors use up the shop's AI key | Limits per address, visitor and widget. A flood from many addresses can still use the widget's total; the merchant can switch it off |
| Too many polling requests on a small server | Slower when idle, stops when hidden. Measure with the test server before R8 |
| Limits hit honest customers behind one address | Main limit per visitor, wider per address; proxy setting tested |
| The shop's site blocks foreign scripts (content policy) | Setup text names the address to allow |
| Unapplied proxy setting | Named in the deploy notes and shown by `messages:check` |
| Meta changes rules or prices | Pages read again per batch; real-number test before release (AC-R8-02) |
| Meta takes long to verify or refuses | Only WhatsApp waits |
| The stand-in behaves unlike Meta | The report says "not tested with a real number" until it is |
| R4 breaks through shared files (`OrderApproval`, `CustomerConversations`, `DeliveryCheck`) | R4's tests unchanged and green; each such batch is reviewed alone |

## 9. Final review additions (2026-12-30)

### Unknown delivery: manual recovery
`unknown` means nobody knows whether the customer got it. The chat is marked `delivery_unknown`. A member opens the chat, takes it over and either writes to the customer or presses the order form's send button, which sends the same quote once more (`OrderQuotes::forMember`). The member is told it may arrive twice. No job, turn or tool does this.

### Duplicate prevention
| Where | Key or guard |
|---|---|
| Incoming (website, planned in W3) | Hash of visitor and `client_id` |
| Incoming (WhatsApp) | Message ID of Meta, as for Messenger |
| Outgoing | One delivery per message, claimed before sending; `unknown` never repeated by itself |
| Summary | Today a sent summary can go out again (asked for again, or a yes that cannot count yet). After W1 an `unknown` one only goes again for a member or a customer's own yes |
| Order | One order per accepted quote; a second press or yes changes nothing |

### W1: measured by
| # | Test | Expected count |
|---|---|---|
| 1 | Outage, then handoff, in one round after `quoteOrder`; and the other order | chat with a person; summaries sent 0, left to send 0; orders 0 |
| 2 | Summary `unknown`, then next turn, `quoteOrder`, unpriced product, retried turn | new summaries 0 in each; chat still marked `delivery_unknown` |
| 2b | Summary `unknown`, then a typed yes; a yes with a question; an older Confirm pressed | summary sent once more each, orders 0 until the next yes |
| 2c | Summary `unknown`, then each of: unpriced product, AI outage, handoff, question answered, ordinary turn | reason stays `delivery_unknown` in all five, and after a later failed or window-closed message; set in a human-handled chat too; cleared by a member's message, an outside answer, back to AI, close, and proof |
| 3 | Same, then a member sends it once | summaries sent exactly 1 more |
| 4 | R4 suites unchanged, both databases, v1, types | all pass |

### Meta: verified and assumed
**Verified with a real account: nothing yet.** **Read in Meta's documentation through a summarising tool (§4.1 table):** to be re-read per batch. **Assumed:** everything under "Not confirmed" in §4.1.

### Visitor's chat after 30 days
The token stops working: the browser can no longer read or continue that chat. **Deleting data is a different matter and is not in R5 or R6.** Messages and orders stay in the merchant's inbox like Messenger chats. **Owner decision (Topu, 2026-12-30):** deletion is the system's responsibility and runs by itself; order records stay; the period is decided before R8, for all channels alike. The visitor's 30 days only ends browser access.

### Not in R5 or R6
Picture upload on the website; WhatsApp templates and any message after 24 hours; marketing or broadcast; email or SMS; data deletion; widget styling options; websockets; other AI providers; merge to `v2` or `main`; production.

**Implementation:** the owner authorized R5 and R6 code on 2026-12-30, to be built without stopping between them, and requires the Reviewer's full agreement first.

**2026-12-30:** the owner confirmed in chat; coding started on `r5/channels`. No separate review for each batch (owner); evidence is the full test run for each commit and one review at the end.
