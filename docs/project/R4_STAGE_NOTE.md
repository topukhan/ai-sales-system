# R4 addition: the stage of a draft (v1's strength with v2's draft)

Asked for by Topu on 2026-12-30, after comparing v1 and v2. **Not part of the design the Reviewer approved; review asked.**

## v1
- A chat was in one mode: `BROWSING`, `ORDERING`, `CONFIRMING`, `HANDOFF`. Name, phone and address sat in slots on the chat, and code asked for the next missing one. Words were read mostly by patterns in code.
- Strong: the next step and what is missing were fixed in code, so behaviour was predictable and easy to test.
- Weak: the stored mode could disagree with the real data; a customer who wrote in another order or in unexpected words could get stuck; an order change edited the order in place.

## v2 before this addition
- One order draft for each chat, filled in any order by the model (through tools) or a person. The server makes the quote; an order needs the customer's yes and a person's approval.
- Strong: free order of conversation; amounts, the yes and the approval are enforced by the server.
- Weak: the model was shown what the draft holds, not which step it is at or what is missing. It had to work that out, and may ask again for something known or not ask for what is missing.

## The addition
- The server works out the stage from the draft, its quote and the chat's orders: `collecting_details`, `ready_for_summary`, `waiting_for_yes`, `ordered` (`Application/Orders/DraftStages`).
- While collecting, it also gives `still_missing`. The model is told both and asks only for what is listed. The order form shows the same.
- The stage is **never stored**, so it cannot drift from the data (v1's weakness). No database change.

## Why this combination
The deterministic part of v1 (which step, what is missing) is back, on the order draft instead of on the whole chat. The free part of v2 stays: any order, any wording, person or model. Questions, delivery charges or a complaint in the middle of ordering need no mode change.

## Limits
- "Ready for the summary" means the details are complete, not that every product can be quoted (a product without a price or sold out is found at the quote).
- The model still writes the question itself. Fixed server questions, as v1 had, would be a further step and need approved texts.
- Prompt is now `sales-7`; no real-model run has used it yet.

## Proof
`tests/Platform/DraftStageTest.php`.
