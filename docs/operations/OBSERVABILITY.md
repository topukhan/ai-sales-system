# Observability — checklist (2026-12-25)

Verified in code this node:
- Health endpoint: `GET /up` (bootstrap/app.php), no auth. Test:
  IndependentRetestTest::test_health_endpoint_ok.
- Logging: config/logging.php, default stack→single
  (storage/logs/laravel.log), daily channel available. Set
  LOG_CHANNEL=daily in production env before cutover.
- Queue: jobs + failed_jobs tables exist (migration 0001_01_01_000002);
  failed jobs inspectable via `php artisan queue:failed`.
- Audit log: audit_logs table; ai.failed stores error class only, never
  provider message/key (P1-2 retest).
- AI outage: visitor message persisted, 202 waiting_merchant, merchant
  manual reply works, retry with same client_message_id adds exactly one
  reply (IndependentRetestTest).

Before production cutover (owner/ops decisions):
- [ ] LOG_CHANNEL=daily + log rotation/retention on VPS.
- [ ] Alert route for 5xx / failed_jobs growth / ai.failed spikes
      (channel is Topu's decision; none configured yet).
- [ ] Queue worker supervision if QUEUE_CONNECTION moves off sync/database
      default; check failed_jobs after each deploy.
- [ ] Uptime check on /up for staging + production domains.
- [ ] Never log visitor tokens, API keys, or raw provider errors —
      re-verify after any provider change.
