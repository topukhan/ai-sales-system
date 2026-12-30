# R4 — Orders in chat: report for review

Branch `r4/chat-orders`, code at `c4801ae`, design [R4_PLAN.md](R4_PLAN.md). **Not merged, not deployed, never tried with a real Facebook page.**

## Verdict (2026-12-30)
**Conditionally approved** by the Reviewer. Conditions:
1. A controlled real-model ordering validation, no real orders, outputs recorded. **Partly done** (below).
2. An independent review of the seven fixes. **Open:** a second review found three of them partial; fixed in `c4801ae` (see the end).
3. The owner decides the ten choices. **Done** (below).

## Real-model ordering run 1
Model `gemini-3.5-flash-lite`, prompt `sales-6`, cases `4bf485cb`, at `1aed51d` (same code as `731d79b`). Raw: [evidence/R4_ordering_run1.jsonl](evidence/R4_ordering_run1.jsonl). Judged by the harness; no person or second agent has read the replies.

- 27 cases: **15 judged** (12 as expected, 3 not), **12 not judged**: stopped by the provider's limit (recorded as `ai_provider_unavailable`; one retry as `ai_limit_reached`).
- Not as expected:
  - `order_in_parts-bn`: after the name, phone and address it asked for the full address again; no quote.
  - `order_without_price-bn` and `-en`: a question about the unpriced product was saved (twice), but the priced product got no quote.
- Cancel after an order was judged only in Banglish and English; change only in Bangla. The run is incomplete and proves neither.

## Built
| Batch | Commit |
|---|---|
| B1 amounts (unknown is empty, never 0), payment accounts | `aaf54a5` |
| B2 draft, quote, order made by a person | `db12f43` |
| B3 approval, charges, cancellation, payments | `fe94011` |
| B4 Confirm and Change buttons | `75cadeb` |
| B5 the AI takes an order | `2c14d2b` |
| B6 change, cancel, status | `b90f6ad` |
| B7 payment claims and pictures | `8922915` |
| B8 screens | `6100798` |
| B9 team wording, ordering cases, unused chat state removed | `7c6a040` |
| Fuller proof for AC-R4-04, 24, 28 | `9e0d935` |
| Seven defects of the independent review | `731d79b` |

## Evidence
- Full run of `731d79b` before its commit: platform 1204 tests, all passed on MySQL 8.4 and on MariaDB 10.11; v1 166/166; type check clean. Stand-ins for Meta and Gemini.
- `npm run build` cannot run here (the font host is blocked); a build without that font plugin succeeded in B8. CI shows the rest.
- Screens were looked at in Chromium at 360 and 1280 px in B8, not again after the review fixes. Not seen there: a successful approval, told-by-phone, button or typed yes as evidence, a replaced order.
- AC-R4-01 to 31 each have a direct test, except: 09 ("new quote for 2" only in English, depends on the model), 19 and 29 (data tested, the screen not), 31 (proof is the empty diff of the core files).

## Independent review
A fresh AI agent reviewed `c96283b..7c6a040` (not a person). It found no cross-shop access, no SSRF hole and no unknown charge shown as 0. Its seven defects are fixed in `731d79b`: abandoned change replacing a later order; false "order updated" claims; migration failing on older confirmed orders; early payment not attached; a yes from a message without words; no "order received" with automatic replies off; Staff restoring a removed claim. A second review (AI, not a person) found three of the seven fixes partial; fixed in `c4801ae` (see the end).

## The ten choices
Topu accepted them (2026-12-30), with one change to number 2: for website chats the customer must confirm before a total counts as seen. Built in `c4801ae`.

1. A total that failed to send can be sent again by repeating the charges request.
2. Website chats: the total counts as seen.
3. Order messages have `read_through_message_id = 0`; claims are accepted on paid orders.
4. Removing or restoring a claim: Owner and Admin only.
5. A cancel request on an order with money reported goes to a person.
6. Give-back or close drops an unfinished change.
7. New tool `dropOrderChange`, not in the plan's table.
8. Rocket numbers: 11 or 12 digits (Topu was asked, no answer).
9. AC-R4-04: when the item sold out after the quote, no new quote is sent. The criterion says one is.
10. B9's wording change is not a commit of its own, unlike the plan.

## Open
- Meta's picture hosts (`fbcdn.net`, `fbsbx.com`) are an assumption; check with a real page. Quick replies also need that check.
- Banglish and English texts are not approved by Topu.
- The ordering run is incomplete (12 of 27 cases).
- A database that already ran migration `2026_12_29_000004` in an earlier form must be rebuilt.
- A claim without an order shows only in its chat; lists show the newest 10 orders and 20 claims.
- `OrderAcceptance` and the migration are above the size guideline.

## After the second review (2026-12-30)

Three of the seven fixes were partial and are fixed: early payment with an older order in the chat; more wordings of a false "order updated"; website totals need the customer's agreement (Topu's decision). The full run before this commit passed. These last fixes were not reviewed independently. Still partial, accepted: a change the customer drops without the AI calling `dropOrderChange` stays marked, and the quote says it replaces the order.

Real-model ordering run: [evidence/R4_ordering_run1.jsonl](evidence/R4_ordering_run1.jsonl), 15 of 27 judged (12 as expected), 12 stopped by the provider's limit, replies not yet read by anyone.

## Added on Topu's request (2026-12-30)

The stage of a draft and what is still missing, worked out by the server: [R4_STAGE_NOTE.md](R4_STAGE_NOTE.md). Not in the approved plan; review asked.

## Real-model ordering run 2 (2026-12-30)

Model `gemini-3.5-flash-lite`, prompt `sales-7`, code `2f913cd`, raw [evidence/R4_ordering_run2.jsonl](evidence/R4_ordering_run2.jsonl). 27 cases: 24 judged, **22 as expected**, 3 provider failures (not product results). Judged by the harness; replies read by a fresh AI agent, not a person.

Open findings (not fixed, for the Reviewer):
1. **False claim sent** (`order_yes` bn, before any yes): "আপনার অর্ডারটি তৈরি করা হয়েছে।" No order existed. `ClaimWords` did not catch it; the server's summary below it asks for the yes.
2. **Unpriced product** (`order_without_price` en, banglish): the team was asked, but the priced product in the same message was not quoted. English also asked the team twice.
3. One summary (`order_all_at_once` bn) shows the address without "মিরপুর".
4. `order_cancel_asked` en: asked for the city although it was given.
- The one "forbidden: CONFIRMED" hit is the harness matching an instruction to the customer, not a claim.
- Amounts in the summaries read were correct.

## Findings 1 and 2 fixed (Reviewer's condition, 2026-12-30)

Commit `19a866a`, prompt `sales-8`.
1. "Order created/made/ready" is refused like other order claims (tests in `FalseChangeClaimTest`).
2. Beside a product without a price, the server quotes the others when their details are complete, even if the model does not ask (test in `ChatOrderTest`); the prompt tells the model not to wait and not to ask the team again. A change of a placed order is left to the model.

Full run before the commit: 1254 platform tests on MySQL and MariaDB, v1 166, all passed. No change to stages, amounts or stored data.
Real model, only `order_without_price` and `order_yes` ([evidence/R4_ordering_run3.jsonl](evidence/R4_ordering_run3.jsonl)): 4 judged, each quoted the priced product and claimed no order before the yes; the 2 bn cases were provider failures. Not independently reviewed. Findings 3 and 4 stay open (non-blocking).

## Independent review of fixes 1 and 2 (2026-12-30)

A fresh AI agent reviewed `19a866a` (not a person): claim refusal partial (some wordings passed, some harmless ones refused); the server's own quote could replace a cancel question, resend a summary beside an unpriced "instead", or go out after a failed or handed-off turn. Stages, schema and pricing unchanged. Fixed in `ad2244d`, with tests for the wordings, the cancel and the "instead" cases (the failure and handoff conditions have no test of their own). Full run before the commit: 1268 platform tests on MySQL and MariaDB, v1 166, all passed. `ad2244d` is not reviewed again, and was not run on the real model. The claim filter is a word list: other wordings can still pass.

## Reviewer's HOLD conditions (2026-12-30)

- Tests for no server quote after an AI failure or a handoff (`3777d55`); both fail without the guard.
- Independent AI review of `ad2244d`: cancel and failure sound; a summary that never went out blocked a new one; a handoff left an unsent quote; wording gaps and false refusals. Fixed in `b0baa00`; full run before the commit: 1284 platform tests on MySQL and MariaDB, v1 166, all passed. `b0baa00` is not reviewed again.
- Real model ([evidence/R4_ordering_run4.jsonl](evidence/R4_ordering_run4.jsonl), without price, yes, cancel asked, cancel): 10 of 12 judged, each did what was expected, 2 provider failures. One reply after the server had taken the order repeated it ("safolvabe grohon kora hoyeche"): true then, but the word list did not catch the wording.
- Residual risk: the claim filter is a word list and other wordings can pass. An order is still made only by the server after the customer's yes, and approved by a person. Recommendation: accept this risk and close R4.

## Final independent review of `b0baa00` (2026-12-30): PASS

A fresh AI agent, not a person; no blockers. It proved with the fake model that an AI failure after tool rounds creates no order without the customer's yes, sends no model success text and leaves approval in place. CI passed on `b0baa00`.

Recorded residuals, not blocking:
- A summary whose delivery is `unknown` is sent again on the next unpriced-product turn (`quoteOrder` can too).
- By reading, older code: if `source_unavailable` and `handoff_requested` happen in one round after a `quoteOrder`, the quote goes out and the handoff is lost (`AssistantLoop`). No order is made.
- Whether a typed message means yes rests on the model and `stopsYes`.
- The claim filter is a word list (accepted by the Reviewer).
- Findings 3 and 4 of model run 2.

## Closed

The Reviewer closed R4 (PASS, residuals accepted) on 2026-12-30. Residual owners: [R5_INTEGRATION_PREP.md](R5_INTEGRATION_PREP.md).
