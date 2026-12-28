# v2 Architecture Review (Opus) — 2026-12-28

- **Reviewed:** planning, ADR 0006–0009, P01–P08, D1–D3 and M2 code at `88ef574`.
- **Status:** awaiting Reviewer approval. No product code was changed. Not independently reviewed.

## Verdict

**Do not restart from zero. Do not merge or continue from M2.10 as it stands.**
Keep the business rules, tenancy and order/payment base. Rebuild the message → AI → order → send path, as one working slice at a time.

The approved rules are mostly right. The main failure is that the code does not implement several of them, and the release gate still marked them PASS.

## (a) Where we are

| Item | Reality |
|---|---|
| `main` | `c5cfc0a`: v1 code + M1 docs |
| M2 | `88ef574`, unmerged, not deployed. 158 files, +11,078/−221 vs `main` |
| v1 | Still the only version that takes an order from chat and sends to Messenger |
| M2 as a product | **Cannot take an order by chat and cannot send a message to a customer** |

Re-run by me at `88ef574`:

| Check | Result |
|---|---|
| M2 suite, MySQL 8.4 | 39/39 pass |
| M2 suite, MariaDB 10.11 (docs say staging uses MariaDB; CI never tests it) | 39/39 pass |
| v1 suite | 164/164 pass |
| Engineering OS validator + its tests | pass |
| My behaviour probes ([source](evidence/v2-review-probes.md)) | 17 run, defects below reproduced |
| Live Gemini / Meta / WhatsApp, browser UI | **Not tested** |

The frontend builds here only with the web font removed, because this sandbox blocks `fonts.bunny.net`. GitHub CI builds it normally.

## (b) Findings

### Wrong — blocks any real use

| # | Observed | Breaks |
|---|---|---|
| 1 | AI calls `proposeOrder` and replies "order placed": **0 orders created**, reply accepted. `searchCatalog`, `quoteDeliveryAndTotal`, `recordOrderDraftSlot`, `proposeOrder` are allowed but do nothing. Tool results never return to the model | ADR 0008 §2 |
| 2 | No send exists. Replies are stored as `queued`, with no job, and audited as `ai.reply_sent`. Missing transport was disclosed as M3 scope; the false audit was not | ADR 0007 |
| 3 | Customer writes after a chat is closed: no new conversation, no reply, ever | ADR 0007 §1 |
| 4 | Queue down during a webhook: first call 500, Meta's retry is dropped as a duplicate. **Message lost**; body is not stored | ADR 0007/0009 idempotency intent |
| 5 | AI step crashes once: event is already `processed`, so retries skip it. No reply, no handoff | P02 fail-closed |
| 6 | Handoff timeout: **nothing dispatches or schedules the job**, though the runbook describes a P03 scheduler. Tests call it by hand | P03 |
| 7 | Handoff sends no acknowledgement; customer sees silence | ADR 0007 §1 |
| 8 | AI says price is 1 taka (real: 850): accepted | "never invent prices" |
| 9 | Output guard is English-only. Bangla/Banglish refund approval, "payment received" and "৫০% ছাড়" all pass, while a correct English refund-policy sentence is blocked. A Bangla refund request with no policy is not handed off by the refund check | P01, P04 |
| 10 | Website channel has no M2 endpoint. CI-01 "3-channel parity" creates website rows directly and calls services; the order is made by the test, not the AI | CI-01, CI-05 |

### Wrong — money, access, data

| # | Observed |
|---|---|
| 11 | Verifying a payment with no stated amount marks the **full total** as paid (1700 of 1700, COD becomes 0) |
| 12 | Merchant "confirm" also stamps `customer_confirmed_at`. The approved design requires the customer's confirmation to exist first |
| 13 | Order without a delivery zone is accepted with charge 0.00 |
| 14 | Last owner can demote themselves: 0 owners left |
| 15 | Removing a member who has an assigned chat: HTTP 500 |
| 16 | Any registered user can be added by numeric ID without consent |
| 17 | Rejected transitions leave **no audit row**: it is written inside the transaction that rolls back |
| 18 | Two orders in one chat create two customer records; the chat is never linked to either |
| 19 | An OpenAI key saved by a merchant is sent to Google. With no merchant key, the platform key is used |
| 20 | Payment screenshots and all non-text messages are dropped without a trace |
| 21 | External catalog with an unchanged version: stale check never refreshes `synced_at`, so **every chat message calls the merchant API**, per product (up to 50, in series, inside a 30s job) |
| 22 | Product created by API has no availability row, so it is invisible to AI and orders (404) |
| 23 | Two quick customer messages get two AI replies |

**Setup gaps:** no M2 code creates a tenant or delivery zone, stores channel credentials, or sets COD fee, free-delivery limit or advance rules.

**Coexistence claim is false.** Docs say v1 and M2 tables coexist. Migrating both into one database fails: `1050 Table 'products' already exists`. CI hides this by using separate databases.

### Sound — verified by code reading and passing tests

- Tenant → shop → channel schema, composite foreign keys, fail-closed context, job context reset, Owner/Admin/Staff checks.
- HMAC on the raw body before parsing; database-level duplicate keys.
- Server-side money calculation, order idempotency, cancel-only orders, claim ≠ verification.
- Second check before sending, so human takeover beats an in-flight AI reply.
- Own thin AI gateway instead of `laravel/ai`. Correct choice for per-merchant keys.
- P01–P08 and D1–D3 as product rules.

### Unnecessary complexity

- `conversation_mode` + free-form `conversation_slots`: nothing uses them to take an order. One `order_drafts` table is simpler.
- `identity_link_events` has no writer. (`ad_attributions` has none either, but it **stays**: INTENT §7 requires attribution. See section (f). An earlier version of this report listed it here by mistake.)
- `shop` and `multi_shop` staff scopes are the same thing with a different count.
- "M2" in permanent names (`M2Action`, `/m2/*`, `m2_tenant_id`): a milestone is not a domain.
- Live merchant API calls while reading the catalog for chat.
- The same status is repeated in CURRENT_STATE, REVIEW_PACKET, HANDOFF, gate and readiness reports; the copies disagree with the code.

### Root cause in the process

Ten nodes were built as horizontal layers; none had to show a customer message producing a real reply or order. Spec IDs were marked PASS when a related service test passed. **New gate: a behaviour is PASS only if a test starts at the public entry point (webhook, widget or UI) and asserts what the customer or merchant receives.**

## (c) Keep / change / redo

| Keep | Change | Redo |
|---|---|---|
| P01–P08, D1–D3, ADR 0006 | Names: drop "M2" | AI orchestration and tools |
| Tenancy, roles, context | Payment amount, customer confirm, zone rule, customer linking | Draft → quote → confirm → order flow |
| Webhook signature + routing | Owner/member rules, audit on rejection | Inbound retry, outbound sending |
| Order/payment/cancel services | Catalog refresh in background | Output safety (not English regex) |
| Inbox services | Migrations: fresh database, squash before first deploy | Website and WhatsApp connections |
| AI gateway contract | Gate reports: correct the false PASS items | Release gate tests |

### Target design (proposed ADR 0010 and 0011)

**ADR 0010 — sales turn**
1. One job per conversation turn; quick messages are combined.
2. AI may call tools for a small fixed number of steps, and each result goes back to it.
3. Tools fill an `order_draft`. The server prices it and creates a versioned quote.
4. The **server**, not the AI, writes the order summary, totals and "order placed" text.
5. An order is created only if the customer replied *after* that exact quote was sent, and the draft has not changed.
6. Any price or amount in AI text must match a tool result, otherwise it is not sent. Refund, discount and payment statements come from server text or go to handoff, in any language.

**ADR 0011 — reliable messages**
1. Store the inbound payload (encrypted, short retention). A repeated or stuck event that is not finished is processed again.
2. Save the reply and its send record in one transaction; a separate job sends it. No network call inside a database lock.
3. Audit "sent" only after the provider accepts, and keep the provider message ID.
4. Final failure → human handoff. Closed Messenger/WhatsApp chat → new conversation. Handoff → one acknowledgement. Timeout job is scheduled.

## (d) Where to start, in order

Start from a new integration branch at `88ef574`, not from `main` and not by merging M2.10. Each node needs Reviewer approval before the next.

| Node | Work | Done when |
|---|---|---|
| **R0** | ADR 0010/0011, correct false PASS claims, new gate rule | Reviewer approves; docs only |
| **R1** | Separate v2 database, neutral names, remove unused tables (not `ad_attributions`), fix 14–17, tenant/shop/channel/policy/zone setup | A new merchant can be fully set up through the app |
| **R2** | Reliable in/out + Messenger sending: 2–7, 23 | Signed webhook → a fixed reply sent once, including after queue failure |
| **R3** | AI catalog answers with real tools: 1 (read tools), 8, 9, 19, 22 | Bangla/Banglish/English cases pass, plus a real-model eval |
| **R4** | Chat ordering and payment claims: 1 (order tools), 11–13, 18, 20 | Full chat order and screenshot claim, from webhook to inbox |
| **R5** | Website widget on the same core: 10 | Same order scenario passes from the widget |
| **R6** | WhatsApp sending | Same scenario passes from WhatsApp |
| **R7** | External catalog background refresh: 21 | No merchant API call per chat message; order still rechecks stock |
| **R8** | Release gate, UI handover, cutover plan | Topu decides on deploy |

Proposed changes, not yet confirmed: CSV product import joins R3 (section (h)); R7 moves to after the first release.

Messenger goes first because Topu's own Page already exists for testing. First coding node after R0 is **R1**.

## (e) Decisions needed from Topu (OWNER_DECISION)

| # | Question | Recommendation | Blocks |
|---|---|---|---|
| Q1 | v2 gets its own empty database, and v1 data is not moved? | Yes; v1 has no real users | R1 |
| Q2 | If a merchant has no AI key, does the platform pay, or is AI off? | AI off, chats go to human | R3 |
| Q3 | After the customer clearly says yes to the final summary, may AI create the order as *pending*, for the merchant to confirm? | Yes | R4 |
| Q4 | Advance payment: fixed amount, percentage, or delivery charge only? | Fixed amount per shop | R4 |
| Q5 | Add the goal in section (f) to INTENT §3? | Yes, with the shorter wording | R0 wording only |
| Q6 | May a merchant use a *free* Gemini key for real customer chats? See section (g) | No: free key for testing, billed key for live chats | R3 go-live |

**Status:** another session reports that Topu accepted the recommendations for Q1–Q5, and moving backup AI and R7 to later, on a call on 2026-12-28. This review has not seen that reply itself, so they stay open until Topu confirms. Q6 is new.

None of these blocks the Reviewer's reading of this report.

## (f) Proposed intent addition: sales insight

Added 2026-12-28 after Topu asked whether reporting and finding business problems fit the current intent, or would only be ideas pushed in later. **Proposal only. INTENT.md is unchanged until Topu approves the wording.**

**Judgement: it fits, as one goal and not as new modules.** INTENT §3 already aims to turn conversations into orders. This goal shows the merchant how well that works, using data the sale already produces.

Rule: an area belongs in the product only if the sales chat or the order produces its data. Otherwise it connects through an adapter, when a merchant needs it.

| Area | In the product | Outside (adapter, later or never) |
|---|---|---|
| Product, shopping, orders | Already the core | — |
| Inventory | Availability status and sync | Exact stock accounting (non-goal, INTENT §5) |
| Analytics, finding problems | Yes, from chats and orders | General business intelligence |
| Marketing | Which ad a chat came from (INTENT §7) | Running campaigns |
| Retention | Recognising a returning customer | Follow-up messages: channel rules and opt-out needed first |
| Finance | Order totals, COD due, verified payments | Bookkeeping |
| Operations | Handoff and team replies | Courier and similar tools |

**Wording.** Proposed to Topu: "Show each merchant, from their own chats and orders, where sales are won or lost and what to fix." I recommend dropping "and what to fix". Chats show *where* a customer stopped, not always *why*, and advice is a separate feature.

**Effect on the plan:** no new node. Reports come after the first release. R1–R4 only keep facts that cannot be recovered later:

| Node | Keep | Lets a later report show |
|---|---|---|
| R2 | Ad referral, when the channel sends one (currently dropped); provider message time | Which ads bring orders; reply speed |
| R3 | Products looked up; handoff reason as a fixed code linked to the message | Asked but not bought; unanswered questions |
| R4 | Every quote version sent, never overwritten, linked to its order; customer linked to chat; cancel reason code | Customers who stopped after seeing price or delivery charge; returning customers |

"Left without ordering" is calculated from a quote with no order. The system must not store a guessed reason. No analytics tables, dashboards or event pipeline are built before the first release.

## (g) Attachable AI providers and tools

Added 2026-12-28. **Topu's direction:** one AI running at the start is enough, but the architecture must let others be attached later. Topu asked for this design to be checked and put in this review.

```mermaid
flowchart LR
  C[Customer message] --> M[Main system<br/>one main AI + its profile]
  M -->|calls when needed| T[Tools shelf]
  T -->|result| M
  M --> R[Reply]
  P[AI providers shelf<br/>merchant's own key] --> M
  subgraph Tool[Inside one tool]
    A[1 Fetch data] --> B[2 Adapter: our format] --> D[3 Optional: own AI<br/>merchant tools only] --> E[4 Result]
  end
  T --- Tool
  P -.-> D
```

**Judgement: it fits** the intent, ADR 0010 and ADR 0008, with the four limits below. It belongs in this system, not a separate project.

**Today's code does not allow it yet:** the AI provider comes from one global setting, only Gemini and a fake exist, tool names are a fixed list, and tools run through name checks in one class.

| Part | Design | Attach later by |
|---|---|---|
| AI provider | Chosen per shop from the merchant's saved provider and key, behind `AiGatewayContract`. The contract must also carry tool calls and tool results | One new gateway class, one registry line |
| Tool | One class: name, description, input rules, risk level, `run` | One new class, one line in the profile that may use it |
| Agent profile | Prompt, tone, knowledge, allowed tools, provider. One profile at the start | One new profile |

**Limits, and where I disagree with the proposal:**
1. **"New file, no other change" is one step too loose.** A tool must also be listed by hand in a profile. That line is the safety check ADR 0008 requires; tools are never discovered automatically or uploaded by merchants. The core code still does not change.
2. **ADR 0008's fixed list becomes one list per profile.** The forbidden tools stay forbidden for every profile, and a test checks this. Tenant and shop always come from the server. Price, order and payment rules stay in the domain services, so no tool or AI can bypass them.
3. **A tool with its own AI is for merchant-side work only**, such as reports. Customer-chat tools stay plain code: a second AI call adds delay, cost and a new place to invent facts. Without a key for that provider, the tool is off.
4. **A provider is offered to merchants only after it passes** the same contract tests and the Bangla/Banglish/English sales cases. Attaching is easy; being reliable is not automatic.

**Shopping, product and order stay one agent**, because they are one conversation. Merchant-side agents (inventory, marketing, finance, analysis) can be added as profiles after the first release. They read and explain; section (f)'s limits on campaigns and bookkeeping do not change.

**Free AI keys — risk.** Google's [Gemini API terms](https://ai.google.dev/gemini-api/terms) say human reviewers may read input on unpaid services, and tell users not to submit personal information there. Order chats contain names, phones and addresses. Paid use is treated differently: prompts are not used to improve products. Hence Q6. Check the terms of every provider added later.

**Do now:** R0 writes this into ADR 0010 and amends ADR 0008. R3 builds the provider registry, tool interface and one profile, with Gemini and the catalog tools. R4 adds the order tools the same way; if that needs a change in the core, the design has failed its test.
**Wait:** second provider, more agents, a router, any screen for creating agents.

## (h) Product import by CSV

**Proposal, not yet confirmed by Topu.** This is a real gap in my plan: v1 has CSV import, the salvage list says to preserve it, and M2 does not have it.

- **Node: R3**, since AI answers need a real catalog. It does not delay R2.
- **Keep from v1:** row-by-row errors, 500-row limit, template file.
- **Change from v1:** v1 rejects existing products, so a second upload cannot update price or stock. Match by the merchant's product code (SKU), never by name; show the changes before saving.
- **Column matching:** a simple step to pick which column is name, price and code.
- **Sources:** each source gets a small plain-code translator into the one existing product format, and saves source + product ID. The database already has both columns; CSV must fill them, or duplicates are not blocked.
- **WooCommerce/Shopify sync:** later, with R7. Products owned by an external system stay read-only here (P06/D1).
