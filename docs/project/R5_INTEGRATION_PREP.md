# R5 and v2 integration preparation

R4 closed by the Reviewer (PASS, residuals accepted) on 2026-12-30. Nothing is merged or deployed. **A merge needs separate authorization.**

## Provenance (checked 2026-12-30)
- `main` `c5cfc0a` (v1), `v2` `e9f5e0d` (R0–R2), `r3/ai-catalog` `c96283b`, `r4/chat-orders` `be01f9f` before this document.
- The line is straight: `v2` ⊂ `r3/ai-catalog` ⊂ `r4/chat-orders` (49 commits after `v2`), so `v2` can be fast-forwarded to R4 without conflicts.
- Those 49 commits are all authored by `topukhan`, with no co-author trailer. CI passed on `be01f9f`.

## Integration boundaries
- Step 1, when authorized: fast-forward `v2` to `r4/chat-orders`. `main` is not touched.
- R5 starts from that line, on its own branch.
- The widget is an adapter: it uses the same conversation turn and `Application/Orders` services. No order, price or claim rule in the widget or its controllers.
- The guards of R4 stay: an order needs the customer's yes and a person's approval. Their tests must stay green.

## Residuals
| Residual | Owner | Mitigation | When |
|---|---|---|---|
| Claim filter is a word list | Implementer; risk accepted by the Reviewer | Order states come from server texts; add wordings found in real chats | Ongoing |
| Summary with `unknown` delivery can be sent twice | Implementer | Treat `unknown` as possibly received before resending | R5 |
| Catalog outage and handoff in one round can lose the handoff (read, not proven) | Implementer | Test first, then check handoff before `source_unavailable` | R5, first batch |
| A typed yes rests on the model and `stopsYes` | Owner and Reviewer | Confirm button; person approves every order | Accepted |
| Unpriced-turn address and city findings (model run 2, 3 and 4) | Implementer | Watch in the next model run | R5 |

## R5 scope (website widget)
AC-R5-01 to 05, plus the **Confirm button** for website totals (owner decision of 2026-12-30), after which a member's recorded consent is the fallback only. First step is the plan (`R5_PLAN.md`) for Reviewer approval; no code before that.

## Still open, outside R5
R3 final report, real-page test on the test server (owner), Banglish and English order texts to approve, `INTENT.md` outdated lines.
