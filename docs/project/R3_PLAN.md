# R3 Plan — AI Catalog, CSV, Providers and Tools

Scope: [AC-R3-01 to AC-R3-26](../engineering/V2_ACCEPTANCE_CRITERIA.md), design in [ADR 0010](../decisions/0010-sales-turn-tools-and-order-authority.md) and [ADR 0008](../decisions/0008-policy-grounding-and-ai-tool-boundaries.md). The AI answers about products, delivery and the shop's rules. No orders, quotes or payments by chat (R4), no external catalog (R7), no deploy.

**Core rule: AI proposes. Deterministic services execute. The server states the facts.**

## Design choices

### Catalog
1. **One service writes products**, for form, API and CSV. It always writes the availability record too, so a product can never be invisible to the AI (F22).
2. **A product code is unique in its shop**, whichever way the product came in. Without a code a product can be made in the form, but not by CSV. Saved codes are trimmed.
3. **CSV in three steps:** upload and match the columns, see what will change, save. The server keeps the rows of the upload; the browser cannot change them in between.
   - UTF-8 and UTF-16, separators comma, semicolon and tab. Other encodings are refused with an explanation.
   - Bangla digits, `৳` and thousands separators are understood in prices. Anything unclear makes a bad row, never a guess.
   - Good rows are saved, bad ones listed with line and reason. Products missing from the file stay as they are.
   - Saving locks the catalog of the shop. A product changed since the preview is not overwritten but listed as a conflict (AC-R3-24, 25).
   - Limits: 1 MB and 2,000 rows a file. Unfinished uploads are erased after a day.
4. **Search** takes several words from the AI, so that it can send Bangla, English and Banglish spellings at once. At most 10 results, the best match first, and the number of all matches.

### AI
5. **A turn is a loop:** the model answers or asks for tools; the results go back to it; at most 4 rounds. The whole turn has one time limit, below the claim of the turn (R2), so a slow model cannot lead to two replies. No database transaction is open during a request.
6. **`AiGatewayContract` carries** system text, messages, tool definitions, tool calls, tool results, and an opaque value that belongs to the provider. Gemini needs the last one: since version 3 it refuses a tool result without its "thought signature".
7. **Providers are a list in code**, one line each. The key goes only to the address of its own provider. **There is no platform key** and no built-in test answer outside tests. The merchant may enter a model name; empty means our default.
8. **A tool is one class**: name, description, input rules, risk, `run`. The `sales` profile lists its tools by hand. R3 has `searchCatalog`, `getProductDetails`, `askMerchant`, `requestHumanHandoff`. Order tools are not offered before R4: no tool does nothing.
9. **Shop, chat and caller come from the server.** A call with an unknown tool, a forbidden argument or the ID of another shop is refused, and the model is told so. Each call is stored in `tool_calls` with tool, result code and product IDs, without what the customer wrote.
10. **Facts in the prompt:** delivery areas and charges, cash on delivery, free delivery, and answers the merchant gave in this chat. A missing charge is "not set", never 0.00. Catalog and customer texts are marked as data, not instructions.

### What may leave
11. **Every number in the AI's text must be a known fact** of this turn (ADR 0010 §4). Otherwise one retry with the reason, then the fallback of the server.
12. **The AI names a topic with its text.** For refund the server sends the merchant's own words; for payment, discount and order status its own fixed text. AI text on these topics is dropped.
13. **Word lists in Bangla, Banglish and English** are the second net. They may only make things safer: towards a person or the fixed text, never the other way.
14. **Each rejected reply is recorded** with a reason code, never with its text.

### When the AI cannot answer
15. **Unknown question** (`merchant_questions`): the customer is told once, the chat stays with the AI. The merchant answers in the inbox. The answer goes to the customer and is known to the AI in this chat only. If the chat was closed or taken over meanwhile, it is saved, not sent, and the merchant sees why.
16. **Whole chat to a person:** refund beyond the policy or without one, complaint, request for a person.
17. **Outage** (wrong key, limit, provider down, broken answers): retries as in R2, except for errors that waiting cannot repair, such as a wrong key. Then one notice to the customer per outage. The merchant sees the reason in the chat and on the setup page. The chat stays with the AI; the next customer message, or "Try again" in the inbox, answers everything still open, once.
18. **No key:** no request leaves the server. New chats start with a person. A chat already with the AI waits for a person, with the reason.
19. **`AUTO_REPLY=off` stays the master switch:** nothing automatic leaves, notices included (Reviewer, R2).

## Batches

| Batch | Work | Criteria |
|---|---|---|
| B1 | Product service, form and list, codes, CSV, search | 20, 21, 22, 23, 24, 25 |
| B2 | Provider list, new contract, Gemini, tools, profile, loop, records, no key | 01, 02, 13, 14, 15, 16, 17, 18 |
| B3 | Checks on the text, topics, refund and handoff, unknown questions, outages, inbox | 03, 04, 05, 06, 07, 08, 09, 10, 11, 12, 19 |
| B4 | Language cases against a real model, report, corrections | 26 |

AC-R3-06 closes a release blocker and the first half of AC-R1-05. Each batch: tests first, then code, then both databases and the v1 suite. A local server stands in for Gemini: it can answer, call tools, lie, follow instructions in catalog text, hang and refuse.

B4 needs a Gemini key. It runs by hand, never in CI, and records model, prompt version and the number of false statements that would have been sent. The Reviewer and Topu see that number before R4.

## Choices made while building
**B1**
- A new product without an availability is in stock; the preview shows it. A number of pieces in a file means out of stock (0) or in stock (above 0); pieces are not counted.
- An empty cell keeps the stored value. A code that is twice in a file makes both lines bad.
- Codes differ only by more than upper and lower case. `১০১` and `101` are two codes, but search finds both.
- A price of 0 is accepted, as before. **For the Reviewer:** should the AI treat 0 as "price not set"? Recommended: yes, built that way in B2.
- In the edit form the last save wins; only the CSV import shows conflicts.
- Installations: the catalog migration changed, so a v2 database made earlier must be made new. nginx needs `client_max_body_size 2m` for files near 1 MB.

**B2**
- The answer to the customer is itself a function call (`reply`), so it arrives in a fixed form together with tools.
- The default model is `gemini-3.5-flash-lite`. The merchant may enter another name.
- Until R4 a customer who wants to order or pay is handed to a person, because there is no order tool yet.
- `tool_calls` stores no search words. A later "asked but not found" report has to read the message in the chat.
- A price of 0 is told to the AI as "price not set".

**B3**
- **Numbers:** a number beside taka, `৳`, Tk or BDT must come from a tool result or the shop's facts. Any other number may also come from the customer. This is stricter than ADR 0010 §4, because "will you give it for 1 taka?" must not make 1 taka an allowed price. A sum the AI worked out itself is refused too; totals come with R4's quote.
- **After two refused texts** the question goes to the merchant, like an unknown question. The customer is told so. The chat is not locked.
- **Topics:** refund: the merchant's words. Payment and discount: fixed text of the server. Order status: to a person, until R4. Delivery and products: AI text, checked.
- **Unknown question:** the notice is added once per open question. The merchant's answer is no takeover: the chat stays with the AI, and a reply being prepared for another question is not thrown away.
- **Outage:** the notice goes after the second failed attempt, about a minute, or at once when waiting cannot help. Attempts go on as in R2. A turn that succeeds ends the outage.
- **Length:** the AI is asked for at most 1,000 characters. A text Messenger would refuse (over 2,000) is refused by us.

Safer option taken while building, **to be confirmed by the Reviewer or Topu:**
1. The outage notice says the message "will be answered later". After the last automatic attempt (five) only a new message of the customer or "Try again" in the inbox starts another.
2. An answer to a question from before a takeover is saved and not sent, also when the chat is back with the AI.
3. "I have paid" reaches the merchant only if the model passes it on. The server does not enforce it before R4.
4. A question about an exchange or another size gets the refund policy, or a person when there is none.
5. After two refused texts the customer's own words are the question to the merchant.
6. The merchant's answer is a fact for the AI in that chat, its numbers included. It is not checked.
7. When cash on delivery is not set or not offered, or its fee is not set, the merchant is asked too.
8. A message that joins a refund question with another question gets only the policy text. Two separate messages both get their answer.

All fixed texts for customers are in `platform/app/Application/Conversations/ServerTexts.php`. Topu has not approved them yet.

## What Google's documentation says
Read through search results on 2026-12-29. **Not tried with a real key.**

| Point | Source |
|---|---|
| `gemini-2.5-flash`, the default in our code, was shut down on 2026-12-01; its calls go to `gemini-3.5-flash-lite` | [Deprecations](https://aistudio.google.com/docs/deprecations) |
| Tool calls carry a signature that must be sent back, otherwise the answer is 400 | [Thought signatures](https://ai.google.dev/gemini-api/docs/generate-content/thought-signatures) |

## Limits that remain
- A true number beside the wrong product or area can pass the checks (ADR 0010 §4). So can an invented feature without a number, a claim in words outside the lists, and free delivery without its condition. B4 measures it.
- The word lists also raise false alarms towards a person or the merchant, for example "please call" or "not delivered yet". How often is unknown until real chats are seen.
- Sizes and colours are separate products, each with its own code. Real variants are not in the first release's criteria.
- The AI does not look at pictures. It asks for the name of the product.

## Risks

| Risk | Answer |
|---|---|
| A weak or free model gives poor answers | Safety does not depend on the model. B4 shows the quality |
| Models are renamed or shut down | The model is a setting; an unknown model is shown to the merchant as the reason |
| Free keys have low limits | One notice per outage, the chat is not lost |
