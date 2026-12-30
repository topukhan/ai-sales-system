# R1 Plan — Foundation and Setup

- **Date:** 2026-12-28. **Status:** done; approved by the Reviewer with conditions on 2026-12-28 ([report](R1_REPORT.md)), in `v2`. AC-R1-05 stays outstanding.
- **Done when:** `AC-R1-01` to `AC-R1-14` in [V2_ACCEPTANCE_CRITERIA.md](../engineering/V2_ACCEPTANCE_CRITERIA.md) each have a named passing test on MySQL 8.4 and MariaDB 10.11.
- **Out of scope:** message sending, AI behaviour, order behaviour, deploy. Existing code for these is renamed, not improved. Channel credentials are only stored.

## Design choices

1. **v1 stays, behind a switch.** `APP_LEGACY_V1=true` loads only v1 routes and v1 migrations; the default `false` loads only v2. One running app uses one of them, with its own database. v1 is kept as reference and regression until R8, and nothing is deleted without Topu's approval.
2. **Migrations:** `database/migrations/` keeps users, cache and jobs. v2 tables move to `database/migrations/platform/`, v1 tables to `database/migrations/legacy/`. v2 was never deployed, so its migrations are rewritten cleanly instead of patched.
3. **Wrong-database guard:** before any command that changes the schema (`migrate`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`), the app checks which tables exist and stops if they belong to the other version. It must run before `migrate:fresh` drops anything.
4. **Neutral names:** `M2Action` → `Permission`, `M2Policy` → `AccessPolicy`, `Controllers/M2` → `Controllers/Merchant`, `Middleware/M2` → `Middleware/Tenancy` and `Middleware/Webhooks`, `/m2/*` → `/merchant/*`, `/m2/webhooks/*` → `/webhooks/*`, `m2_tenant_id` → `active_tenant_id`, `tests/M2` → `tests/Platform`, `phpunit.m2.xml` → `phpunit.platform.xml`.
5. **Removed now:** `identity_link_events` (no writer). `conversation_slots` and `conversation_mode` go in R4, when `order_drafts` replaces them. `ad_attributions` stays.
6. **History must not block removal.** "Who did it" columns point to `users`, not to memberships. Only the current assignee points to a membership. Removing a member unassigns their chats and deletes the membership in one transaction.
7. **Last owner:** every change to an owner locks the tenant row first, then counts owners.
8. **Invitations:** one row per invited email with role, shops, hashed token and a 7-day expiry. Accepting requires a signed-in account with the same email. The inviter's right to grant that role is checked again at acceptance. The link is emailed and shown once to the inviter, because a self-hosted shop may have no mail server.
9. **Rejected changes are audited after the rollback.** The domain exception carries the audit facts. One helper runs the transaction, and writes the row once the rollback is complete.
10. **Setup changes and their audit row are one transaction.** If the audit cannot be written, nothing is saved.
11. **Setup status** is one service that lists each missing setting, the safe default in use, and whether it blocks anything.

| Setting missing | Default in use |
|---|---|
| Delivery areas | Charge shown as not set |
| COD fee / free-delivery limit | 0 / none |
| Advance rule | Off |
| Refund policy | Refund questions go to a person |
| Handoff timeout | No apology is sent |
| AI key | AI off, people handle chats |
| Channel credentials | Channel cannot send |

## Batches

| Batch | Work | Criteria |
|---|---|---|
| B1 | Switch, migrations, guard, names, CI on both databases | 01, 02, 03 |
| B2 | Last owner, member removal, invitations, audit on rejection, access checks on every route | 06–11, 13, 14 |
| B3 | Sign-up, tenant, shop, channel credentials, policy, areas, charges, setup status, external mode off, small mobile-first screen | 04, 05, 12 |

Each batch: tests first, then code, then both v2 databases and the v1 suite.

## Risks

| Risk | Answer |
|---|---|
| The rename breaks something silently | All existing suites must pass before and after, with the same test count |
| The guard blocks a correct database | Tested for empty, v1 and v2 databases in both modes, through the real command |
| Same-moment tests are unreliable | Two real processes held at a known point, not timing by `sleep` |
| v1 staging deploys this branch by mistake | The guard refuses, because the default mode is v2 |
