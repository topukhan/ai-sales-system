# Review Packet (`REVIEW_PACKET.md`) — M2 Node 2.9 (Security, Integration & Release-Gate)

> **Status:** M2.1–M2.8 **APPROVED** (`dd7ed50`); **M2.9 AUTHORIZED** (`full MySQL 8.4 suite, 25-table migrate+rollback/remigrate, tenant isolation all modules, Role×Shop/IDOR, webhook HMAC/replay/dedup, HUMAN/CLOSED+pre-send, merchant authority/stale, AI guards/unavailable, order idempotency/payment/cancel, frontend build+Pint+static+regression, secrets absent repo history/logs, final CI report+release checklist.`). **M2.10 & deployment NOT started.**

## 1. Objective
Execute and document the comprehensive M2.9 Security, Integration & Release-Gate audit across all M2.1–M2.8 modules on real MySQL 8.4, close any remaining audit/parity gaps (`CI-01`, programmatic route middleware & Domain boundary audits, `nesbot/carbon` security advisory patch), verify zero secrets across repo history and logs, and deliver `docs/project/M2_RELEASE_GATE_REPORT.md`.

## 2. Business Context
- Verifies all locked policies (`P01`–`P08`), decisions (`D1`–`D3`), accepted ADRs (`0006`–`0009`), and all 46 golden specs (`NT-01`–`NT-08`, `CH-01`–`CH-10`, `PA-01`–`PA-10`, `OS-01`–`OS-10`, `CI-01`–`CI-08`) with zero weakened safeguards before M2.10 final review.

## 3. Requirements (Reviewer M2.9 Checklist)
1. **Real MySQL 8.4 full suite & 25-table rollback/remigrate:** Full `phpunit.m2.xml` (`38/38` tests across 10 test classes) + explicit `migrate:fresh` -> `migrate:rollback --step=7` -> `migrate` on MySQL 8.4 locally and in CI (`m2-mysql`).
2. **All-module security & boundary audit:** Added `ReleaseGateArchitectureAndParityTest.php` verifying every `m2/*` route's middleware (`auth`, `ResolveTenantContext`, `ResolveShopContext`, pre-parse HMAC), Domain purity (`0` `Http`/`Infrastructure`/`Laravel\Ai` imports), `CI-01` Website/Messenger/WhatsApp shared-core parity, and E2E signed webhook -> AI -> HUMAN takeover -> Order -> Payment -> Cancel flow.
3. **Dependency & secret hygiene:** `composer audit` caught 2 advisories on `nesbot/carbon < 3.17.0` (`GHSA-5cvh-686p-h46c` medium, `GHSA-3hfg-7jjg-93f8` low) -> patched cleanly (`3.16.1 -> 3.17.0`, now `0` advisories). Scanned all 487 tracked files, full Git history (`git log --all -p`), and `platform/storage/logs/laravel.log` (`0` secret hits).
4. **Static, style, build & regression:** `php -l`, Pint `--test` (`121` files), max M2 production file size `294` lines (`<= 300` threshold), Vite `npm run build`, legacy v1 `164/164` PHPUnit, Engineering OS validator & Python evals (`6/6`).
5. **Release-gate report & honest known issues:** Delivered [docs/project/M2_RELEASE_GATE_REPORT.md](docs/project/M2_RELEASE_GATE_REPORT.md) with security matrix, 46-spec golden mapping, release checklist, and explicit known limitations.

## 4. Proposed Changes (`m2/node-2-9-release-gate` from `dd7ed50`)
- **Tests:** `platform/tests/M2/ReleaseGateArchitectureAndParityTest.php`.
- **Security Patch:** `platform/composer.lock` (`nesbot/carbon` `3.16.1 -> 3.17.0` resolving 2 advisories).
- **Release-Gate Report & Handoff:** `docs/project/M2_RELEASE_GATE_REPORT.md`, `CURRENT_STATE.md`, `REVIEW_PACKET.md`, `docs/project/HANDOFF.md`.

## 5. Affected Modules
- `tests/M2`, `platform/composer.lock`, `docs/project/M2_RELEASE_GATE_REPORT.md`, and handoff docs.
- **Untouched:** `main` (`c5cfc0a`), `archive/pre-rebuild-v1` (`711f55e`), all M2.2–M2.8 production code (zero safeguards weakened), v1 code/views, `tools/*`, legacy Python.

## 6. Architectural Implications
- Locks permanent CI enforcement against accidental unprotected M2 routes, Domain boundary leaks, or channel core divergence (`CI-01`).

## 7. Risks
- Documented honestly in `docs/project/M2_RELEASE_GATE_REPORT.md` §4 (no live Gemini/Meta network verification without real credentials; cutover & deploy gated on M2.10 + Topu).

## 8. Research References
- Audited against `ADR 0006`–`0009`, `CRITICAL_FLOWS.md`, `GOLDEN_TEST_SPECS.md`, `SECURITY_BASELINE.md`, and `security-audit` skill guidance.

## 9. Test Strategy
- Full local + CI MySQL 8.4 `phpunit.m2.xml` (`38/38`), 25-table migrate/rollback/remigrate, v1 `164/164`, Vite `npm run build`, Pint `--test`, `php -l`, `composer audit`, secret scan, `validate.py`, `test_validator.py`, `run_fake.py`, `eval/run_eval.py`.

## 10. Implementation Evidence
- **Implemented:** `ReleaseGateArchitectureAndParityTest.php`, `nesbot/carbon` `3.17.0` lockfile security patch, `docs/project/M2_RELEASE_GATE_REPORT.md`.
- **Tests written:** `3` new release-gate tests (route/boundary audit, `CI-01` 3-channel parity, full E2E pipeline) bringing M2 MySQL 8.4 suite to `38` tests across `10` test files.
- **Tests executed & passed:** Full local MySQL 8.4 `phpunit.m2.xml`, v1 `164/164`, Vite build, Pint `--test`, `composer audit` (`0`), secret scan (`0`), validator/evals; exact assertion counts & CI run IDs reported in Notion `LATEST`.
- **Tests failed:** `0`.
- **Not tested:** Live external Gemini/Meta/merchant network calls (no real secrets in sandbox); staging/production cutover (deferred to M2.10/M3 with Topu approval).
- **Independently reviewed:** Not yet (awaits Reviewer approval before M2.10).
- **UI changes / Deployed:** `No` / `No`.

## 11. Open Questions
- None blocking M2.9.

## 12. Required Approvals
- **Reviewer (Architecture Authority):** Approve M2.9 security/integration/release-gate evidence & CI and authorize **M2.10** (final M2 milestone review).
