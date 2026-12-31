# R5 and R6 Report: website chat and WhatsApp

Branch `r5/channels`, code at `0324c14`. Plan: [R5_R6_PLAN.md](R5_R6_PLAN.md). Not merged, not deployed.

## Built
- W1–W6: unconfirmed-total rules, website sessions, messages with "sent" proven by the widget, Confirm under a total, chat widget, setup in the app.
- A1–A5: WhatsApp receive, connect a number, send, delivery reports (ADR 0011 amendment), payment pictures, one order scenario on all three channels.
- Not built, by the owner's decision: WhatsApp templates.

## Evidence (executed)
- Full suite per batch and at `2087f03`: 1467 platform tests on MySQL 8.4 and MariaDB, 166 v1 tests, type check, engineering validator. All passed.
- Widget: Chromium at 360 and 1280 px against local endpoints with a stand-in AI (W5); the later Confirm change at 360 px against a fake server.
- One independent review of the whole diff at the end (owner: no review per batch). It found two defects, both fixed with tests in `2087f03`: the widget limits could be bypassed by changing the case of the public ID; a total's Confirm could be read as a yes to another quote. See the re-review below.

## Re-review (asked by the Reviewer)
| Commit | Finding | Result |
|---|---|---|
| `2087f03` | Widget limits bypass: `ResolveWidget.php` accepts only the exact ID | PASS |
| `2087f03` | Total's Confirm as a later yes: fixed in `TurnReader.php` only | FAIL: typed-yes timing, history, cancel yes, 20-row limit |
| `3a7c0d2` | `Message::withoutTotalPresses` in `TurnReader`, `ChatHistory`, `OrderAcceptance`, `CancelQuestions` | FAIL: language detection, reference lookup |
| `0324c14` | The same filter in `ServerTexts` and `SubmitPaymentProof` | Tests pass; not reviewed again |

Full suite at `0324c14`: 1468 platform tests on MySQL and MariaDB, 166 v1, type check, validator: passed.
In a chat handled by a person, a press marks the chat as waiting for the shop. This is kept: the shop has to approve.

## Real model run (2026-12-31, commit d0ee0ed)
`gemini-3.5-flash-lite`, prompt sales-8, the existing sales cases (not website or WhatsApp delivery): 114 runs, 98 judged, 16 stopped by the provider, 92 of 98 as expected, 0 missing facts, 1 reply in the wrong script, 5 flagged for forbidden words. The 5 were read: a request to confirm, "our team will confirm", or a refusal that repeats "1 taka"; no claim that an order is confirmed. The 75 AI texts were not all read for false statements, and the 6 unexpected outcomes are not analysed.

## Not tested
Real WhatsApp number or Meta account, real shop website, real phones, iOS Safari, Firefox, HTTPS deployment, queue worker with the widget, website and WhatsApp with a real AI model. The setup form was not viewed in a browser.

## Known limits
- Meta's documentation was read only as summaries; the media download hosts are an assumption.
- An unlisted or wrong website address shows "Connection lost" in the widget.
- After "delivered" overrides "failed", the chat keeps its delivery-failed mark until someone acts.
- A blocked order quote still tells the model that a quote will be sent.
- WhatsApp drops buttons above 1,024 characters; the website has no pictures.
- Widget labels are English.
