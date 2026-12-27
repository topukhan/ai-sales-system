# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A, B1–B3 APPROVED; Phase B4 submitted**)
- **Current phase:** M1 Phase B — **Batch B4** (`ADR 0009`: Orders, Customer Identity, Payments & External Sync) authored on `m1/phase-b-design`; **B5 paused until B4 verification/review** (**M2 NOT authorized**)
- **Active branch:** `m1/phase-b-design` (branched from approved `m1/phase-a-design` at `f9b38e1`; `main` untouched at `d5c4ba0`)
- **Last verified commit:** `dc3edbf` on `m1/phase-b-design` — both GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` `52063565573`, `ci` `52063565638`); `main` verified green at `d5c4ba0` (`51950128439`, `51950128335`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/*`, `tools/*`, `.github/*`, or legacy Python; zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26):** APPROVED (#1–#29) & merged to `main` (`abed743` / `d5c4ba0`).
- **M1 Phase A (`f9b38e1`):** APPROVED by Reviewer ChatGPT on 2026-12-27.
- **M1 Phase B1 (`d0890f2`, CI PASS `52061657522` & `52061657528`):** APPROVED (`ADR 0006` Accepted).
- **M1 Phase B2 (`4feabae`, CI PASS `52062333767` & `52062333721`):** APPROVED (`ADR 0007` Accepted).
- **M1 Phase B3 (`dc3edbf`, CI PASS `52063565573` & `52063565638`):** APPROVED (`ADR 0008` Accepted).
- **M1 Phase B4 — Orders, Customer Identity, Payments & External Sync (`ADR 0009`):**
  - Authored [ADR 0009](docs/decisions/0009-orders-identity-payments-and-external-sync.md): tenant-scoped `normalized_phone` primary + `conversation_id` with non-blocking `duplicate_phone_warning` (`P05`), server-authoritative `bcmath` snapshots & idempotent creation, payment claim (`SUBMITTED`) ≠ verified (`Owner`/`Admin` only, order stays `PENDING`, `P04`), cancel-only lifecycle with zero `DELETE` (`P07`, `D1`), `EXTERNAL_API` vs `INTERNAL` authority with HMAC-verified idempotent webhooks & monotonic stale-event guard (`D1`, `P06`), and deterministic test specs `OS-01`–`OS-10`.
  - Marked `ADR 0008` `Accepted` and registered `ADR 0009` in [docs/decisions/README.md](docs/decisions/README.md).

## Active Work
- Verifying B4 locally + in GitHub Actions CI on `m1/phase-b-design` and overwriting Notion `LATEST` (`TURN: Muse`) before starting B5.

## Pending Work (Paused Until B4 Tests + Review Pass)
- **M1 Phase B5:** Critical Flows, Golden Test Specs (all 7 mandatory safeguards + v1 test bucket mapping + M1 `laravel/ai` & frontend routing evaluation), and final M1 exit review packet — sequenced per Reviewer authorization.
- **M2+ (NOT AUTHORIZED):** Technical foundation & product implementation.

## Blockers
- **M1 Phase B5 paused on:** B4 local/CI tests passing and Reviewer ChatGPT approval of B4 (`ADR 0009`).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) and [ADR 0009](docs/decisions/0009-orders-identity-payments-and-external-sync.md) (unversioned external webhooks fall back to `occurred_at` monotonic guard; duplicate phone warnings remain non-blocking without silent account merge).

## Repository vs Runtime State
- **Repository state:** `main` untouched at `d5c4ba0`; approved Phase A on `m1/phase-a-design` (`f9b38e1`); accepted B1–B3 + proposed B4 on `m1/phase-b-design`; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` v1 and legacy Python untouched.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **Approved B3 (`dc3edbf`) CI:** BOTH SUCCEEDED (`engineering-os` `52063565573`, `ci` `52063565638`).
- **Phase B4 local checks:** Executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6); GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** Phase A & B1–B3 APPROVED; B4 (`ADR 0009`) awaits Reviewer approval before B5.

## Next Action
1. Run local checks, push B4 on `m1/phase-b-design`, and verify green GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
2. Overwrite Notion `LATEST` (`TURN: Muse`), append 1-line history on root Agent Relay, and pause until B5 authorization.
