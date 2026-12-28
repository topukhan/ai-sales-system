# R1 Report — Foundation and Setup

Code: branch `r1/foundation`, commits `7c01932` (B1), `f48c0c5` (B2), `5f0eaef` (B3). Plan: [R1_PLAN.md](R1_PLAN.md).
No Messenger, AI or order behaviour was changed, except that refused order, payment and chat changes now keep their audit row. Nothing is deployed or merged.

**Reviewer, 2026-12-28:** approved and merged to `v2`. AC-R1-05 stays **outstanding** until AC-R3-06 and AC-R4-10 pass; both are release blockers. Shops as a list on the invitation: approved. Unassigning chats: approved with audit and reassignment safeguards (AC-R2-33). TypeScript check in CI: required (AC-R2-34). The advance-rule mapping stays provisional and is settled by AC-R4-14.

## Results

| Suite | MySQL 8.4 | MariaDB 10.11 |
|---|---|---|
| v2 (`phpunit.platform.xml`) | 288/288 | 288/288 |
| v1 (`phpunit.xml`, SQLite) | 166/166 | — |

The implementer ran them, then a second full run was made from the reviewed code. The flow from registration to a finished setup was also run in Chromium at 360 px and 1280 px.

## Criteria

| ID | Result | Main test (`platform/tests/Platform/`) |
|---|---|---|
| AC-R1-01 | Pass | `MigrationCycleTest` |
| AC-R1-02 | Pass | `WrongDatabaseGuardTest`: 36 combinations through real `php artisan` processes |
| AC-R1-03 | Pass | `NeutralNamesTest` |
| AC-R1-04 | Pass | `FirstSetupTest`, public routes only |
| AC-R1-05 | **Partly** | `SetupStatusTest`. Every missing setting is named with what really happens. Two of those defaults are not safe yet, see below |
| AC-R1-06 | Pass | `TeamChangeTest::test_the_last_owner_cannot_be_demoted_or_removed` |
| AC-R1-07 | Pass | `SameMomentTest::test_two_owners_cannot_both_lose_their_role` |
| AC-R1-08 | Pass | `TeamChangeTest::test_removing_a_member_unassigns_their_chats_and_keeps_everything_they_did` |
| AC-R1-09 | Pass | `InvitationTest::test_an_invited_person_gets_access_only_by_accepting` |
| AC-R1-10 | Pass | `InvitationTest::test_every_unusable_invitation_gets_the_same_answer_and_gives_no_access` |
| AC-R1-11 | Pass | `RejectedChangeAuditTest` |
| AC-R1-12 | Pass | `ExternalCatalogModeTest` |
| AC-R1-13 | Pass | `MerchantRouteAccessTest`, built from the real route list |
| AC-R1-14 | Pass | `ChangedAccessWhileSignedInTest` |

Same-moment tests use two PHP processes, and wait until the database reports both requests waiting. Protections were removed one at a time to prove that the tests fail without them.

## Known gaps, each with a criterion in a later node

| Gap today | Fixed by |
|---|---|
| Without a delivery area an order gets a charge of 0.00 | AC-R4-10 |
| Without a refund policy the AI may still answer refund questions in Bangla | AC-R3-06 |
| Without a merchant key a platform key, or the built-in test answers, can still reply | AC-R3-14 |
| "Required" advance blocks approval of an order, against amended P04 | AC-R4-14 |
| Removing a member while the AI writes in their chat could deadlock (found by reading, not reproduced) | AC-R2-31, new |
| Page and number IDs are not checked with Meta, so somebody can claim one first | AC-R2-32, new |

The setup page describes the first three as they are.

## Choices for the Reviewer
1. Advance rule: Off and Ask are stored for orders as `none`, Required as `partial`. The amount is stored and not used until R4.
2. An invitation keeps its shops as a JSON list, checked when created and again when accepted.
3. Moving a member to another shop also unassigns the chats they can no longer see. The plan covered removal only.
4. Strict TypeScript passed in a manual check, but CI does not enforce it. That needs two development packages (`typescript`, `vue-tsc`).

## Not tested
Real Gemini, Meta, WhatsApp and SMTP. CI does not run a browser. The v1 rollback of `create_messenger_adapter_tables` fails on MySQL and MariaDB; this is an old v1 bug, not fixed.
