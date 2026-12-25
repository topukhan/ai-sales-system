# M1 Release Candidate Checklist
Updated 2026-12-25. Status: PASS = evidence exists; BLOCKED-OWNER = Topu
decision/input needed; PENDING = agent work remaining.

| Gate | Status | Evidence / blocker |
|---|---|---|
| Merchant auth + tenancy isolation | PASS | TenancyIsolationTest, cross-tenant 404/403 |
| Widget slice (origin, token, idempotency) | PASS | WidgetSlice/Fetch/Abuse tests |
| Order flow (catalog price, confirmation, idempotent) | PASS | OrderFlowTest; forged price ignored |
| Inbox + manual reply + orders UI | PASS | InboxTest; visual-check overflow 0 |
| Security audit P1 fixes + independent retest | PASS | SECURITY_AUDIT_2026-12-25.md, IndependentRetestTest |
| Security headers | PASS (code) | SecurityHeaders middleware + LoadAbuseTest; staging smoke after deploy |
| Load/abuse (duplicate burst, rate limit, polling) | PASS (tests written) | LoadAbuseTest; parent VPS verify |
| AI outage resilience | PASS | IndependentRetestTest outage case |
| Password reset | PASS | PasswordResetTest; mail log driver |
| Backup/restore drill | PASS | 2026-12-25 staging drill, 18 tables restored |
| Staging regression script | PASS | tools/staging-smoke/smoke.sh |
| CI (MySQL migrate + tests + build) | PASS | GitHub Actions via deploy key |
| Production cutover plan + rollback | PASS (plan) | docs/operations/PRODUCTION_CUTOVER.md |
| Observability checklist | PASS (doc) | docs/operations/OBSERVABILITY.md |
| SMTP configured + mail tested | BLOCKED-OWNER | SMTP provider/credentials decision |
| Gemini key + live provider test | BLOCKED-OWNER | API key (env only) |
| Meta test assets (Messenger) | BLOCKED-OWNER | Own app/page; design ready |
| Order policy COD/delivery | BLOCKED-OWNER | Business policy decision |
| Stock/availability model | PASS (design) | Topu 2026-12-25: count-based (site DB sync) + status-based manual (in/low/out), one normalized model, order revalidates; inventory non-goal. docs/architecture/AVAILABILITY.md; implementation pending |
| Backup frequency/retention | BLOCKED-OWNER | Retention decision |
| Cutover window + approval | BLOCKED-OWNER | Explicit approval to switch traffic |
| Async AI queue worker | BLOCKED-OWNER | Design ready; worker operation decision |
| Alert route (who/where) | BLOCKED-OWNER | Observability decision |

Rule: no cutover while any BLOCKED-OWNER gate is open. Production Python
demo stays untouched until Topu approves the switch.
