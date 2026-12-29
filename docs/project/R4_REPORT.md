# R4 — Orders in chat: report for review

Branch `r4/chat-orders`, code at `731d79b`, design [R4_PLAN.md](R4_PLAN.md). **Not merged, not deployed, never tried with a real Facebook page or a real AI model.**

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
A fresh AI agent reviewed `c96283b..7c6a040` (not a person). It found no cross-shop access, no SSRF hole and no unknown charge shown as 0. Its seven defects are fixed in `731d79b`: abandoned change replacing a later order; false "order updated" claims; migration failing on older confirmed orders; early payment not attached; a yes from a message without words; no "order received" with automatic replies off; Staff restoring a removed claim. **Those fixes were not reviewed again.**

## Choices to confirm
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
- The ordering evaluation cases have not run against a model.
- A database that already ran migration `2026_12_29_000004` in an earlier form must be rebuilt.
- A claim without an order shows only in its chat; lists show the newest 10 orders and 20 claims.
- `OrderAcceptance` and the migration are above the size guideline.
