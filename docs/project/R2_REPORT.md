# R2 Report — Messenger In and Out

Code: branch `r2/messenger-delivery`, commits `00679aa` (B1), `d53e5c8` (B2), `8ce8960` (B3), and `07d7a15` (type check). Plan: [R2_PLAN.md](R2_PLAN.md).
The commit message of `8ce8960` says "unfinished". It was saved while the last checks ran; its code is complete, and the results below are for exactly that commit.

A fixed reply stands in for the AI. No order, catalog or AI answer was built. Not merged to `v2` or `main`. `bfb4453` (B1 and B2, without B3) runs on `test-sales` for Topu's test.

## Results at `8ce8960`

| Suite | MySQL 8.4 | MariaDB 10.11 |
|---|---|---|
| v2 (`phpunit.platform.xml`) | 526/526 | 526/526 |
| v1 (`phpunit.xml`, SQLite) | 166/166 | — |

Strict TypeScript, code style of the R2 files, `validate.py` and `test_validator.py` pass. The inbox and setup page were opened in Chromium at 360 px and 1280 px. B2 also ran on PHP 8.4 with MariaDB 11.8, the versions of the server: 408 of 426 application tests passed; the other 18 need Redis or npm, which were missing there.

**Everything was sent to a local server that behaves like Meta. The real Meta was never used.**

## Criteria

33 pass. AC-R2-11 and AC-R2-35 depend on choices 1 and 2 below. The last column names what only a real page can confirm.

| ID | Result | Main test (`platform/tests/Platform/`) | Open with the real Meta |
|---|---|---|---|
| AC-R2-01 | Pass | `SendingTest::a_message_gets_one_reply_at_the_right_customer…` | Permissions, real send |
| AC-R2-02 | Pass | `SendingTest::a_clear_refusal_is_final…` | Real error codes |
| AC-R2-03 | Pass | `MessageRecoveryTest::…while_the_queue_is_down…` | |
| AC-R2-04 | Pass | `MessageRecoveryTest::…while_the_database_is_down…` | Meta's own repeat |
| AC-R2-05 | Pass | `InboundMessageTest::a_repeated_webhook…` | |
| AC-R2-06 | Pass | `SameMomentMessageTest::the_same_webhook_twice…` | |
| AC-R2-07 | Pass | `MessageRecoveryTest::the_scheduler_finishes…` | |
| AC-R2-08 | Pass | `MessageRecoveryTest::a_reply_that_kills_every_worker…` | |
| AC-R2-09 | Pass | `SendingTest::a_chat_after_a_closed_one…` | |
| AC-R2-10 | Pass | `SameMomentMessageTest::two_first_messages…` | |
| AC-R2-11 | **Choice 1** | `HandoffMessagesTest::a_chat_that_the_ai_hands_over…` | Real send |
| AC-R2-12 | Pass | `HandoffRecoveryTest::the_scheduler_alone_starts_the_apology…` | Real send |
| AC-R2-13 | Pass | `SameMomentHandoffTest::no_apology_follows…` | |
| AC-R2-14 | Pass | `SameMomentHandoffTest::two_schedulers_at_once…` | |
| AC-R2-15 | Pass | `AutomaticReplyTest::three_messages_in_a_row…` | |
| AC-R2-16 | Pass | `SendingCheckTest::a_new_message_replaces…` | |
| AC-R2-17 | Pass | `SameMomentSendingTest::a_person_who_takes_over_first…` | |
| AC-R2-18 | Pass | `ChannelReportsTest::an_echo_settles…` | That the echo carries our reference |
| AC-R2-19 | Pass | `SendingRecoveryTest::a_worker_that_died_after_its_claim…` | |
| AC-R2-20 | Pass | `ChannelReportsTest::reports_in_any_order…` | Meaning of the watermark |
| AC-R2-21 | Pass | `BrokenChannelTest::messages_wait…` | A token that really expired |
| AC-R2-22 | Pass | `SendingCheckTest::after_24_hours…` | Meta's exact window |
| AC-R2-23 | Pass | `MessageContentTest::an_attachment_is_shown…` | Real attachments |
| AC-R2-24 | Pass | `ChannelReportsTest::an_answer_on_facebook…` | Facebook's instant replies may look like a person |
| AC-R2-25 | Pass | `MessageContentTest::the_ad_a_customer_came_through…` | Real ad data |
| AC-R2-26 | Pass | `HeartbeatRecoveryTest::the_dashboard_warns…` | |
| AC-R2-27 | Pass | `MessageContentTest`, three tests on content | |
| AC-R2-28 | Pass | `InboundMessageTest::one_broken_event…` | |
| AC-R2-29 | Pass | `InboundMessageTest::…unknown_or_inactive_channel…` | |
| AC-R2-30 | Pass | `SendingRecoveryTest::an_echo_settles…` | As 18 |
| AC-R2-31 | Pass | `SameMomentTeamTest::both_finish…` | |
| AC-R2-32 | Pass | `PageConnectionTest`, `SameMomentSendingTest::two_businesses…` | `debug_token`, `subscribed_apps` |
| AC-R2-33 | Pass | `FreedChatsTest` | |
| AC-R2-34 | Pass | `TypeCheckTest`, and a CI step | |
| AC-R2-35 | **Choice 2** | `MessageRecoveryTest::with_automatic_replies_off…` | |

Same-moment tests use two PHP processes. Protections were removed one at a time (32 in B3) to see the tests fail. One in B3 survives: the "already done" mark of an apology, because the claim of the sweep and the unique key protect as well. The retry after a database deadlock has no test of its own.

## Choices for the Reviewer
1. **Notice when a member takes over (AC-R2-11).** The criterion says every handover. Built: only when the AI hands over, because a member who takes over is about to write. Recommended: keep it and change the criterion. One condition to change otherwise.
2. **Apology while automatic replies are off (AC-R2-35).** Built: a shop that set a time limit still gets its one apology, because the limit is the merchant's own switch and the text is not an answer. The words "no automatic answer" can be read more strictly. If so, one condition changes.
3. **An unknown result is never repeated**, also for the apology. A person sees it in the inbox.
4. **"Connect with Facebook" is missing from the plan** (found after a question from Topu on 2026-12-29). One Meta app serves all merchants, so its ID, secret and verify token are set once per server, and each page has its own token, stored encrypted per channel. But a merchant has to paste that token by hand today, and can make one for our app only with a role in it. That is enough for a test and not for real merchants. INTENT asks for guided authorization where the platform supports it. Recommended: a new criterion for a connect button that fetches the token itself, required before the first real merchant, together with Meta's App Review. The Reviewer decides in which node.

## Choices for Topu
1. Wording of the two fixed texts in Bangla, Banglish and English (`HandoffMessages.php`).
2. How long records about webhooks for unknown pages are kept (`system_audit_logs`). They hold no message text. Recommended: 90 days. Today they are never erased.
3. When a merchant switches a page off, v2 stops using it but does not cancel it at Meta, because v1 may use the same page. Cancelling can come with the cutover.

## Known gaps
| Gap | Where it is settled |
|---|---|
| Merchants cannot connect a page without a role in our Meta app | Choice 4 |
| Real Meta never tried | Topu's test on `test-sales`, then AC-R8-02 |
| A reply longer than 2000 characters is refused by Meta | R3, with the AI |
| If Meta cannot be reached while a token is entered again, a working page is off until the next check | Open |
| `webhook_events` keeps its rows, without content, for ever | Before release |
| WhatsApp receives but does not send | R6 |
| AC-R1-05, AC-R3-06, AC-R4-10, provisional advance rule (AC-R4-14) | Unchanged from R1 |

## For installations
B3 changes a migration, so a database made from an earlier R2 commit must be made new (part D of the [test steps](../operations/V2_TEST_SERVER.md)). There are 28 v2 tables.
