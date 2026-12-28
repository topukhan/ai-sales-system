# M2 Deployment, Migration, Queue & Rollback Runbook (`M2_DEPLOYMENT_AND_ROLLBACK_RUNBOOK.md`)

> **Status:** RUNBOOK ONLY — NOT EXECUTED. External `test-sales` and `sales` servers stay untouched until explicit Reviewer M2.10 approval and Topu authorization. Never paste real secrets into git, chat, or Notion.


> **Do not use yet (2026-12-28).** For the isolated v2 test use [V2_TEST_SERVER.md](V2_TEST_SERVER.md). M2.10 is not to be deployed. The `P03` scheduler step below has nothing to run until R2, and v2 needs its own empty database. This runbook is rewritten and practised in R8.

## 1. Pre-Deployment Backup & Safety Gate
1. Confirm GitHub Actions CI (`engineering-os` + `ci` incl. `m2-mysql` & `platform`) is `success` on the exact commit SHA to deploy.
2. On the target VPS (separate directory from Python demo `/var/www/projects/ai-sales-system`):
   - Create timestamped backup directory `/root/backups/ai-sales-m2-YYYYMMDD-HHMM/`.
   - Dump existing MySQL/MariaDB database: `mysqldump --single-transaction --routines --triggers <db_name> > db-predeploy.sql && sha256sum db-predeploy.sql > checksums.sha256`.
   - Back up current `.env` (`chmod 600`) and nginx site config (`cp /etc/nginx/sites-available/<site> /etc/nginx/sites-available/<site>.bak`).
3. Verify backup integrity (`sha256sum -c checksums.sha256`) before changing any file or running any migration.

## 2. Production `.env` & Redis Verification Checklist
Create/update `.env` on the VPS only (`chmod 600`, owned by deploy user):
- **Core & Session Security:** `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY=<generated_once>`, `LOG_CHANNEL=daily`, `LOG_DAILY_DAYS=14`, `SESSION_DRIVER=database`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`.
- **Database:** `DB_CONNECTION=mysql` (MySQL 8.4 / MariaDB with InnoDB & strict mode; dedicated least-privilege DB user).
- **Redis & Rate-Limiting (Recommended before Production Traffic):**
  1. Install `php8.3-redis` and `redis-server` on VPS; verify `php -m | grep -i redis`.
  2. Configure `/etc/redis/redis.conf`: `bind 127.0.0.1 ::1`, `protected-mode yes`, strong `requirepass`, `maxmemory-policy noeviction` for queue safety (or separate Redis instance for cache/rate-limit).
  3. Set `.env`: `REDIS_CLIENT=phpredis`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT=6379`, `REDIS_PASSWORD=<vps_only>`, `REDIS_DB=0`, `REDIS_CACHE_DB=1`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`.
  4. Verify connectivity without printing secrets: `php artisan tinker --execute="echo Illuminate\Support\Facades\Redis::connection('cache')->ping();"`.
  5. Note: `config/queue.php` `retry_after=90` is strictly > M2 job `$timeout=30` (prevents mid-flight duplicate delivery).
- **Webhooks & AI (Platform Env Only; Merchant Secrets Stay Encrypted in DB):**
  - `META_APP_SECRET`, `META_VERIFY_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`, `WEBHOOK_REPLAY_WINDOW_SECONDS=300`, `WEBHOOK_QUEUE=default`, `AI_PROVIDER=gemini` (or `fake` until Topu enables live AI), `GEMINI_API_KEY` (optional fallback; per-merchant BYOK overrides in `ai_provider_configs`).

## 3. Build, Artifact Sync & 25-Table Migration Procedure
1. Build frontend & install production PHP dependencies:
   ```bash
   composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
   npm ci && npm run build
   ```
2. Run migrations (use a dedicated M2 database during staged rollout to keep v1 completely isolated):
   ```bash
   php artisan migrate --path=database/migrations/0001_01_01_000000_create_users_table.php \
     --path=database/migrations/0001_01_01_000001_create_cache_table.php \
     --path=database/migrations/0001_01_01_000002_create_jobs_table.php \
     --path=database/migrations/m2 --force
   php artisan migrate:status
   ```
3. Warm Laravel caches:
   ```bash
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   ```

## 4. Queue Worker & `P03` Timeout Scheduler Supervision
1. Run dedicated systemd worker unit (`ai-sales-m2-worker.service`):
   ```ini
   ExecStart=/usr/bin/php /var/www/projects/<env>/platform/artisan queue:work --queue=default --sleep=3 --tries=3 --timeout=30 --max-time=3600
   Restart=always
   RestartSec=5
   ```
2. On every code deploy, run `php artisan queue:restart` so workers drain gracefully without aborting in-flight `TenantAwareJob` transactions.
3. Configure cron for Laravel scheduler (`* * * * * cd /var/www/projects/<env>/platform && php artisan schedule:run >> /dev/null 2>&1`) and monitor `php artisan queue:failed` + `webhook_events WHERE status='failed'`.

## 5. Post-Deploy Smoke Verification (Staging First)
- [ ] `GET /up` returns `200`.
- [ ] Unauthenticated `GET /m2/audit-logs` returns `401`; authenticated user without `m2_tenant_id` session returns `403`.
- [ ] Unsigned `POST /m2/webhooks/messenger`, `/m2/webhooks/whatsapp`, `/m2/webhooks/merchant/1` return `403` before JSON parse.
- [ ] `DELETE /m2/shops/{shop}/orders/{id}` returns `405` (`P07`).
- [ ] Cross-tenant spot check returns `404`; `Staff` payment-verify spot check returns `403`.
- [ ] `storage/logs/laravel-*.log` and `audit_logs` show zero tokens, zero API keys, and zero raw Graph/Gemini bodies.

## 6. Rollback Procedures
**Trigger:** Any smoke check failure, 5xx spike, tenant-isolation anomaly, queue failure storm, or Topu stop instruction.
1. **Application / Traffic Rollback (Instant):**
   - Stop queue worker (`systemctl stop ai-sales-m2-worker`) so no new jobs mutate state.
   - Restore previous nginx `.bak` config (`cp /etc/nginx/sites-available/<site>.bak /etc/nginx/sites-available/<site> && nginx -t && systemctl reload nginx`).
   - Verify previous service returns `200`.
2. **Schema Rollback:**
   - **Pre-traffic / zero live order data ONLY:** `php artisan migrate:rollback --path=database/migrations/m2 --step=7 --force` (verified clean in CI `m2-mysql`).
   - **After live traffic / orders exist (`P07` safety):** NEVER drop live order tables via `migrate:rollback`; restore from the verified pre-deploy `db-predeploy.sql` backup or fix forward on staging after capturing `orders`/`audit_logs` snapshot.
3. **Cutover Script Guard:** `tools/prod-cutover.sh` defaults to `--dry-run` and requires explicit `--execute` + `CONFIRM_PROD_CUTOVER=YES` + interactive TTY; never run `--execute` from automated CI or without Topu's approval.
