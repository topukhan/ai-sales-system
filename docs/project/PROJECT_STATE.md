# Project State
Last updated: 2026-12-25 (Asia/Dhaka)

## Current milestone
M1 — Laravel platform scaffold + website vertical slice.

## Active work
M1 scaffold + merchant auth/tenancy + website widget slice Implemented+Tested in platform/ (Laravel 13.49.0, Vue 3, Widget public_id + origin check, tenant-bound Conversation/Message, idempotent client_message_id, FakeProvider catalog-grounded replies, Gemini behind env, embed public/widget.js, audit log). Tests 15/15 (67 assertions), npm build OK. Not Deployed; production untouched.

## Completed work
- Read-only reconnaissance + independent challenge (2026-12-25).
- Owner decisions: history preservation not required; production unchanged
  by default during M0; prototype = baseline; MIT holder Tofayel Ahmed Topu;
  commits only as Topu, no co-author.
- Prototype baseline verified: run_fake OK, golden eval 6/6 (2026-12-25).

## Pending work
- Published to GitHub main (4b8c480) except .github/workflows file (app lacks workflows permission; add manually). M1 decisions made: Laravel 13 + Vue, MySQL, switchable filesystem disk, website slice, own Meta assets, production sales.topukhan.pro.bd with backup/rollback.
- Product architecture/stack milestone after M0. Messenger/WhatsApp/tenancy
  are not implemented.

## Blockers
None for M0. Product build blocked on post-M0 architecture decisions.

## Known risks
History split local vs GitHub; single-tenant prototype; production demo
running on manual deploy; auth/session weaknesses in prototype. See RISKS.md.

## Last verified commit
Prototype baseline 8759a75 (local master) before M0 commits.

## Repository state
Local master + GitHub main snapshot; owner allows clean restart.

## Runtime state
Demo live at sales.topukhan.pro.bd (VPS systemd+nginx). Untouched by M0.

## Next recommended action
Order flow from conversation + merchant inbox; CI workflow manual add; MySQL verification; production cutover with backup/rollback.
