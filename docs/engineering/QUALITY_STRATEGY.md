# Quality & Testing Strategy

## 1. Recommended Tooling Baseline (Evaluated in M0; Validated in M1/M2)
- **Backend (recommended, subject to M1/M2 validation):** Pest PHP (unit, feature, architecture `arch()` tests, type coverage), Laravel Pint (strict PSR-12 formatting), PHPStan + Larastan (static analysis).
- **Frontend (recommended, subject to M1/M2 validation):** TypeScript strict mode (`tsc --noEmit`), ESLint, Prettier, Vitest + `@vue/test-utils` component tests.
- **Governance:** `scripts/engineering-os/validate.py` + `scripts/engineering-os/test_validator.py` (valid repo pass + deliberately malformed fixture fail), run on every push/PR in CI.

## 2. Twelve Required Testing Layers
Not all layers are built in M0; M0 locks the strategy and CI gates, M2 scaffolds the test harness, and M3+ populates module coverage:
1. **Unit tests:** Pure domain rules, pricing calculations (`bcmath`), state transitions, typed slot validators, phone/origin normalizers.
2. **Application tests:** Use-case actions, transactions, orchestration boundaries.
3. **Database integration tests:** Real MySQL 8.x migration checks, composite foreign keys, uniqueness/idempotency constraints.
4. **HTTP / API tests:** Validation, status codes, JSON contracts, CSRF/Origin/CORS, pagination, rate limits.
5. **Tenant-isolation tests:** Cross-tenant read/write/delete denial (`404` no existence leak), cross-shop isolation, identifier tampering, nested resources, queued job tenant context.
6. **Architecture tests (Pest `arch()`):** Enforce layer boundaries (Domain independent of Http/Infrastructure/AI SDK transport), `declare(strict_types=1)`, no debug calls (`dd`/`dump`/`ray`), security preset.
7. **Queue & retry tests:** Async dispatch, `WithoutOverlapping`/idempotency under retries, backoff, permanent vs transient failure handling, tenant context isolation across consecutive jobs.
8. **Webhook idempotency tests:** Raw-body HMAC verification, duplicate `mid`/event delivery produces zero duplicate messages/replies/orders, out-of-order/retry safety.
9. **Channel adapter tests:** Website widget, Facebook Messenger (24h window, echoes, postbacks, quick replies, token validation), WhatsApp (templates, 24h window, signed webhooks).
10. **Frontend screen tests:** Loading, empty, error, and success states; permission & shop-context visibility; responsive mobile-first overflow checks.
11. **AI evaluation tests:** Deterministic fakes/mocks in CI; separate opt-in live-provider evaluations recording model, provider, prompt version, criteria, expected business outcome, and actual result (never exposing credentials).
12. **Security & authorization tests:** RBAC (`owner`/`admin`/`staff`), encrypted secrets never serialized/logged, prompt-injection resistance, non-enumerating auth/reset flows, dependency audits (`composer audit`, `npm audit`).

## 3. Golden Behavioral Test Invariants (Mandatory)
Test **meaningful business outcomes**, never fragile exact AI wording. Salvage and preserve verified v1 invariants:
- AI uses only authoritative catalog product/price/availability data (never invents products, prices, discounts, or stock counts).
- Hallucinated AI output cannot create or mutate an order without backend validation.
- Required customer confirmation is enforced before merchant confirmation; cancelled orders never resurrect from remembered slots.
- Duplicate webhooks or repeated order requests never create duplicate orders or replies.
- Cross-tenant and cross-shop data is never accessible or leaked via search/errors.
- COD, delivery zones, free-delivery thresholds, and advance-payment policies are strictly merchant/shop-configured.
- Interrupted or stale conversations recover safely (30-min `ORDERING` expiry, bare-ordinal snapshot guards).
- Human handoff pauses AI replies and preserves full conversation context.
- Customer identities across Website/Messenger/WhatsApp are never merged on weak identifiers.
- Manual stock management (`status`) is never presented as exact inventory accounting.
- Greeting/religious expressions mirror the customer's own usage (migrated from legacy `eval/test-cases.json`).

## 4. Evidence Policy (Mandatory in Every Report)
Every engineering report and `REVIEW_PACKET.md` must distinguish:
`Implemented` | `Tests written` | `Tests executed` | `Tests passed` | `Tests failed` | `Not tested` | `Independently reviewed` | `Not independently reviewed` | `UI changes` | `Deployed`.

Never claim a test passed without executing it. Never weaken a golden assertion merely to make a change pass.

### Gate rule (2026-12-28)
A behaviour is `PASS` only if a test starts at a public entry point (webhook, widget, dashboard request or the real scheduler) and asserts what the customer or merchant receives. A passing service test is reported as `service level only`. "Concurrent" requires two real database connections. Full rules: [V2_ACCEPTANCE_CRITERIA.md](V2_ACCEPTANCE_CRITERIA.md).

## 5. Validator Scope (Honest Boundaries)
`scripts/engineering-os/validate.py` verifies structural governance only (required files, skill metadata, `CURRENT_STATE.md` sections, `REVIEW_PACKET.md` sections, internal markdown links). It does **not** prove architectural soundness, code correctness, or security — those remain governed by tests and independent review.
