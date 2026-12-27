# Current State (`CURRENT_STATE.md`)

> **Authority:** Single authoritative execution snapshot for the repository (replaces retired `docs/project/PROJECT_STATE.md`, approved by Topu & Reviewer on 2026-12-26). Update in the same change that modifies reality, with verifiable evidence. Never mark planned work completed.

- **Last updated:** 2026-12-27 (Asia/Dhaka)
- **Current milestone:** `M1 — Domain & Architecture Foundation` (**Phase A, B1, B2 APPROVED; Phase B3 submitted**)
- **Current phase:** M1 Phase B — **Batch B3** (`ADR 0008`: Policy Grounding, AI Tool Authorization & Fail-Closed Guards) authored on `m1/phase-b-design`; **B4+ paused until B3 verification/review** (**M2 NOT authorized**)
- **Active branch:** `m1/phase-b-design` (branched from approved `m1/phase-a-design` at `f9b38e1`; `main` untouched at `d5c4ba0`)
- **Last verified commit:** `4feabae` on `m1/phase-b-design` — both GitHub Actions CI workflows **SUCCEEDED** (`engineering-os` `52062333767`, `ci` `52062333721`); `main` verified green at `d5c4ba0` (`51950128439`, `51950128335`); preservation tag `archive/pre-rebuild-v1` intact at `711f55e`
- **UI / App / Prod changes:** `No` (zero changes to `platform/*`, `tools/*`, `.github/*`, or legacy Python; zero deployment; `test-sales`/`sales` untouched)

## Completed Work
- **M0 — Engineering Operating System First (2026-12-26):** APPROVED (#1–#29) & merged to `main` (`abed743` / `d5c4ba0`).
- **M1 Phase A (`f9b38e1`):** APPROVED by Reviewer ChatGPT on 2026-12-27.
- **M1 Phase B1 (`d0890f2`, CI PASS `52061657522` & `52061657528`):** APPROVED (`ADR 0006` Accepted).
- **M1 Phase B2 (`4feabae`, CI PASS `52062333767` & `52062333721`):** APPROVED (`ADR 0007` Accepted).
- **M1 Phase B3 — Policy Grounding & AI Tool Boundaries (`ADR 0008`):**
  - Authored [ADR 0008](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md): no promise without active merchant `ShopPolicy`, ambiguous refund -> `HUMAN` handoff, AI never verifies payment (`SUBMITTED` only, `Order` stays `PENDING`), server-bound `TenantContext`/`ShopContext` + strict tool allowlist (forbidden mutation tools never registered), fail-closed on unknown/stale/outage + post-output guard, versioned `ShopPolicy` + sanitized `audit_logs`, and deterministic tests `PA-01`–`PA-10`.
  - Marked `ADR 0007` `Accepted` and registered `ADR 0008` in [docs/decisions/README.md](docs/decisions/README.md).

## Active Work
- Verifying B3 locally + in GitHub Actions CI on `m1/phase-b-design` and overwriting Notion `LATEST` (`TURN: Muse`) before starting B4.

## Pending Work (Paused Until B3 Tests + Review Pass)
- **M1 Phase B4+:** Remaining Phase B deliverables (Orders/Payments/External Sync/Customer Identity ADR, Critical Flows, Golden Test Specs, and M1 exit review packet) sequenced per Reviewer authorization.
- **M2+ (NOT AUTHORIZED):** Technical foundation & product implementation.

## Blockers
- **M1 Phase B4 paused on:** B3 local/CI tests passing and Reviewer ChatGPT approval of B3 (`ADR 0008`).

## Known Risks
See [docs/project/RISKS.md](docs/project/RISKS.md) and [ADR 0008](docs/decisions/0008-policy-grounding-and-ai-tool-boundaries.md) (prompt injection / unbacked promises mitigated by forbidden-tool exclusion + deterministic post-output guard + server-bound tool context).

## Repository vs Runtime State
- **Repository state:** `main` untouched at `d5c4ba0`; approved Phase A on `m1/phase-a-design` (`f9b38e1`); accepted B1–B2 + proposed B3 on `m1/phase-b-design`; `archive/pre-rebuild-v1` intact at `711f55e`; `platform/` v1 and legacy Python untouched.
- **Runtime / production state:** External `test-sales` and `sales` servers untouched. Zero deploy, zero pull, `tools/prod-cutover.sh` not executed.

## Verification Evidence
- **Approved B2 (`4feabae`) CI:** BOTH SUCCEEDED (`engineering-os` `52062333767`, `ci` `52062333721`).
- **Phase B3 local checks:** Executed prior to commit (`validate.py`, `test_validator.py` 6/6, `run_fake.py`, `eval/run_eval.py` 6/6); GitHub Actions CI run IDs recorded in Notion `LATEST` upon push.
- **Independent review:** Phase A, B1, B2 APPROVED; B3 (`ADR 0008`) awaits Reviewer approval before B4.

## Next Action
1. Run local checks, push B3 on `m1/phase-b-design`, and verify green GitHub Actions CI (`engineering-os.yml`, `ci.yml`).
2. Overwrite Notion `LATEST` (`TURN: Muse`), append 1-line history on root Agent Relay, and pause until B4 authorization.
